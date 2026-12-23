<?php
namespace Vorwerk\Portal\Admin;

use Vorwerk\Portal\Data\Audit;
use Vorwerk\Portal\Data\Repository;
use Vorwerk\Portal\Engine\RewardEngine;
use Vorwerk\Portal\Notify\Notifier;
use Vorwerk\Portal\Portal\ProgramPage;
use Vorwerk\Portal\Support\Util;

/**
 * Moves program configuration (campaigns, reward rules, settings) between sites as JSON.
 * People, enrollments, sales, rewards, audit entries and files are never exported.
 */
final class ConfigTransfer
{
    public const FORMAT    = 'vorwerk-earning-config';
    public const SCHEMA    = 1;
    public const PAGE      = 'vw-tools';
    private const MAX_SIZE = 1048576;
    private const TTL      = 10 * MINUTE_IN_SECONDS;

    /** Exported campaign columns => type. */
    private const CAMPAIGN = [
        'campaign_code'        => 'code',
        'campaign_name'        => 'text255',
        'base_unit_value'      => 'decimal',
        'start_date'           => 'datetime',
        'end_date'             => 'datetime',
        'enroll_open_date'     => '?date',
        'enroll_close_date'    => '?date',
        'lock_date'            => '?datetime',
        'enroll_period_strict' => 'bool',
        'window_cap_at_end'    => 'bool',
        'enroll_backdate_days' => '?uint',
        'status'               => ['draft', 'active', 'locked', 'archived'],
    ];

    /** Exported matrix_rules columns => type (enum lists match Database/Schema.php). */
    private const RULE = [
        'rule_label'                => 'text150',
        'target_role'               => ['advisor', 'studio_owner'],
        'program_option'            => ['all', 'option_a_december'],
        'metric_basis'              => ['personal_units', 'downline_total_units', 'combined_units', 'active_advisors_count', 'orientation_completed', 'enrollment'],
        'qualifier_min_units'       => 'uint',
        'min_units'                 => 'uint',
        'max_units'                 => '?uint',
        'window_days'               => '?uint',
        'fixed_window_start'        => '?date',
        'fixed_window_end'          => '?date',
        'calculation_mode'          => ['fixed_per_unit', 'flat_bonus', 'percentage_of_base', 'formula_expr'],
        'reward_category'           => ['cash_vnd', 'tm7_device', 'voucher_vnd', 'milestone_gift'],
        'reward_item_name'          => '?text150',
        'reward_funded_by'          => ['vvn', 'studio_owner'],
        'reward_unit_cost_excl_vat' => '?decimal',
        'max_awards_per_recipient'  => '?uint',
        'tier_behavior'             => ['bracket_only', 'progressive_slice', 'cumulative_stack'],
        'reward_value'              => 'decimal',
        'formula_expression'        => '?text255',
        'priority_order'            => 'uint',
        'is_active'                 => 'bool',
    ];

    /** Copied program columns (Copy program in Campaign & Rules uses the same lists as export). */
    public static function campaign_fields(): array
    {
        return self::CAMPAIGN;
    }

    public static function rule_fields(): array
    {
        return self::RULE;
    }

    /** Settings (wp_options) carried in the file. "notify" = email templates and recipient lists. */
    private const SETTINGS = ['serial_pattern' => 'vw_ep_serial_pattern', 'notify' => Notifier::OPTION];

    public static function hooks(): void
    {
        add_action('admin_post_vw_ep_export', [self::class, 'export']);
        add_action('admin_post_vw_ep_import', [self::class, 'upload']);
        add_action('admin_post_vw_ep_import_confirm', [self::class, 'confirm']);
        add_action('admin_post_vw_ep_import_cancel', [self::class, 'cancel']);
    }

    private static function guard(string $action): void
    {
        if (!current_user_can('vw_manage')) {
            wp_die('You do not have permission to do this.', 403);
        }
        check_admin_referer($action);
    }

    private static function key(string $what): string
    {
        return 'vw_ep_import_' . $what . '_' . get_current_user_id();
    }

    private static function back(array $args = []): void
    {
        wp_safe_redirect(add_query_arg($args + ['page' => self::PAGE], admin_url('admin.php')));
        exit;
    }

    /** One-time message shown on the next screen load. */
    public static function flash(string $type, array $lines): void
    {
        set_transient(self::key('msg'), ['type' => $type, 'lines' => $lines], self::TTL);
    }

    public static function take_flash(): ?array
    {
        $msg = get_transient(self::key('msg'));
        delete_transient(self::key('msg'));
        return is_array($msg) ? $msg : null;
    }

    // ------------------------------------------------------------------ export

    public static function build(array $campaignIds = []): array
    {
        $campaigns = [];
        foreach (Repository::campaigns() as $c) {
            if ($campaignIds && !in_array((int) $c['id'], $campaignIds, true)) {
                continue;
            }
            $row = array_intersect_key($c, self::CAMPAIGN);
            $row['rules'] = array_map(static function (array $rule): array {
                return array_intersect_key($rule, self::RULE);
            }, Repository::rules((int) $c['id'], false));
            $campaigns[] = $row;
        }
        $settings = [];
        foreach (self::SETTINGS as $key => $option) {
            $value = get_option($option, null);
            if ($value !== null && $value !== false) {
                $settings[$key] = is_array($value) ? $value : (string) $value;
            }
        }
        return [
            'format'         => self::FORMAT,
            'schema'         => self::SCHEMA,
            'plugin_version' => VW_EP_VERSION,
            'exported_at'    => gmdate('c'),
            'source_site'    => home_url(),
            'settings'       => $settings,
            'campaigns'      => $campaigns,
        ];
    }

    public static function export(): void
    {
        self::guard('vw_ep_export');
        $ids  = array_map('intval', (array) ($_POST['campaigns'] ?? []));
        $data = self::build($ids);
        Audit::log('config_export', 'vw_campaigns', 0, null, ['campaigns' => array_column($data['campaigns'], 'campaign_code')]);

        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="vorwerk-earning-config-' . gmdate('Ymd') . '.json"');
        echo wp_json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    // ------------------------------------------------------------------ import

    public static function upload(): void
    {
        self::guard('vw_ep_import');
        $file = $_FILES['config'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            self::flash('error', ['Choose a configuration file to import.']);
            self::back();
        }
        if ((int) $file['size'] > self::MAX_SIZE || strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION)) !== 'json') {
            self::flash('error', ['The file must be a .json export of up to 1 MB.']);
            self::back();
        }
        $result = self::parse((string) file_get_contents($file['tmp_name']));
        if (isset($result['errors'])) {
            self::flash('error', $result['errors']);
            self::back();
        }
        set_transient(self::key('data'), $result, self::TTL);
        self::back(['step' => 'preview']);
    }

    /**
     * Parses and validates an export. Returns the clean data, or ['errors' => [...]].
     */
    public static function parse(string $json): array
    {
        $data = json_decode($json, true);
        if (!is_array($data) || ($data['format'] ?? '') !== self::FORMAT) {
            return ['errors' => ['This is not a Vorwerk Earning configuration file.']];
        }
        if ((int) ($data['schema'] ?? 0) < 1 || (int) $data['schema'] > self::SCHEMA) {
            return ['errors' => ['This file was made by a newer version of the plugin. Update the plugin, then import again.']];
        }
        $errors    = [];
        $campaigns = [];
        $codes     = [];
        foreach ((array) ($data['campaigns'] ?? []) as $i => $c) {
            $where = 'Program #' . ($i + 1);
            if (!is_array($c)) {
                $errors[] = "{$where}: not an object.";
                continue;
            }
            if (is_string($c['campaign_code'] ?? null) && preg_match('/^[A-Za-z0-9_\-]{1,50}$/', $c['campaign_code'])) {
                $where = 'Program ' . $c['campaign_code'];
                if (isset($codes[$c['campaign_code']])) {
                    $errors[] = "{$where}: appears twice in the file.";
                }
                $codes[$c['campaign_code']] = true;
            }
            $before = count($errors);
            $clean  = self::clean($c, self::CAMPAIGN, $where, $errors);
            if (count($errors) === $before && $clean['end_date'] < $clean['start_date']) {
                $errors[] = "{$where}: the end date is before the start date.";
            }
            $rules = [];
            foreach ((array) ($c['rules'] ?? []) as $j => $rule) {
                $rw = "{$where}, rule #" . ($j + 1);
                if (!is_array($rule)) {
                    $errors[] = "{$rw}: not an object.";
                    continue;
                }
                $r = self::clean($rule, self::RULE, $rw, $errors);
                if (!empty($r['fixed_window_start']) && !empty($r['fixed_window_end']) && $r['fixed_window_end'] < $r['fixed_window_start']) {
                    $errors[] = "{$rw}: the fixed window ends before it starts.";
                }
                $rules[] = $r;
            }
            $clean['rules'] = $rules;
            $campaigns[]    = $clean;
        }
        if (!$campaigns && empty($data['settings'])) {
            $errors[] = 'The file contains no programs or settings.';
        }

        $settings = [];
        foreach (self::SETTINGS as $key => $option) {
            if (!isset($data['settings'][$key])) {
                continue;
            }
            if ($key === 'notify') {
                [$value, $bad] = Notifier::sanitize($data['settings'][$key]);
                if ($bad) {
                    $errors[] = 'Settings, notifications: ' . implode(' ', $bad);
                    continue;
                }
                $settings[$key] = $value;
                continue;
            }
            $value = is_scalar($data['settings'][$key]) ? (string) $data['settings'][$key] : '';
            if ($key === 'serial_pattern' && @preg_match($value, '') === false) {
                $errors[] = 'Settings: the serial number pattern is not a valid regular expression.';
                continue;
            }
            $settings[$key] = $value;
        }

        if ($errors) {
            return ['errors' => array_slice($errors, 0, 50)];
        }
        return [
            'source_site'    => sanitize_text_field((string) ($data['source_site'] ?? '')),
            'exported_at'    => sanitize_text_field((string) ($data['exported_at'] ?? '')),
            'plugin_version' => sanitize_text_field((string) ($data['plugin_version'] ?? '')),
            'settings'       => $settings,
            'campaigns'      => $campaigns,
        ];
    }

    /** Validates one row against a column map; missing optional (?) columns become null. */
    private static function clean(array $row, array $map, string $where, array &$errors): array
    {
        $out = [];
        foreach ($map as $col => $type) {
            $value    = $row[$col] ?? null;
            $nullable = is_string($type) && $type[0] === '?';
            $type     = is_string($type) ? ltrim($type, '?') : $type;
            if ($value === null || $value === '') {
                if ($nullable) {
                    $out[$col] = null;
                    continue;
                }
                if (!array_key_exists($col, $row) && in_array($type, ['bool', 'uint', 'decimal'], true)) {
                    $out[$col] = 0; // older files may lack a newer numeric column
                    continue;
                }
                $errors[] = "{$where}: {$col} is required.";
                continue;
            }
            if (is_array($type)) {
                if (!in_array((string) $value, $type, true)) {
                    $errors[] = "{$where}: {$col} has an unknown value \"" . sanitize_text_field((string) $value) . '".';
                }
                $out[$col] = (string) $value;
                continue;
            }
            switch ($type) {
                case 'code':
                    $value = (string) $value;
                    if (!preg_match('/^[A-Za-z0-9_\-]{1,50}$/', $value)) {
                        $errors[] = "{$where}: {$col} must be 1-50 letters, digits, - or _.";
                    }
                    break;
                case 'text150':
                case 'text255':
                    $value = trim(sanitize_text_field((string) $value));
                    if (mb_strlen($value) > ($type === 'text150' ? 150 : 255)) {
                        $errors[] = "{$where}: {$col} is too long.";
                    }
                    break;
                case 'uint':
                    if (!is_numeric($value) || (float) $value < 0 || floor((float) $value) !== (float) $value) {
                        $errors[] = "{$where}: {$col} must be a whole number of 0 or more.";
                    }
                    $value = (int) $value;
                    break;
                case 'decimal':
                    if (!is_numeric($value) || (float) $value < 0) {
                        $errors[] = "{$where}: {$col} must be a number of 0 or more.";
                    }
                    $value = (string) $value;
                    break;
                case 'bool':
                    $value = (int) (bool) $value;
                    break;
                case 'date':
                    if (!Util::date($value)) {
                        $errors[] = "{$where}: {$col} must be a date (YYYY-MM-DD).";
                    }
                    $value = (string) $value;
                    break;
                case 'datetime':
                    $value = (string) $value;
                    if (!preg_match('/^(\d{4}-\d{2}-\d{2})(?: (\d{2}):(\d{2}):(\d{2}))?$/', $value, $m) || !Util::date($m[1])
                        || (isset($m[2]) && ((int) $m[2] > 23 || (int) $m[3] > 59 || (int) $m[4] > 59))) {
                        $errors[] = "{$where}: {$col} must be a date and time (YYYY-MM-DD HH:MM:SS).";
                    } elseif (!isset($m[2])) {
                        $value .= ' 00:00:00';
                    }
                    break;
            }
            $out[$col] = $value;
        }
        return $out;
    }

    /** What the import would do with each program: new, replace or skip. */
    public static function plan(array $data): array
    {
        $plan = [];
        foreach ($data['campaigns'] as $c) {
            $existing = Repository::campaign_by_code($c['campaign_code']);
            if (!$existing) {
                $action = 'new';
            } elseif (Repository::campaign_in_use((int) $existing['id'])) {
                $action = 'skip';
            } else {
                $action = 'replace';
            }
            $plan[] = ['campaign' => $c, 'existing' => $existing, 'action' => $action];
        }
        return $plan;
    }

    public static function pending(): ?array
    {
        $data = get_transient(self::key('data'));
        return is_array($data) ? $data : null;
    }

    public static function cancel(): void
    {
        self::guard('vw_ep_import_confirm');
        delete_transient(self::key('data'));
        self::back();
    }

    public static function confirm(): void
    {
        self::guard('vw_ep_import_confirm');
        $data = self::pending();
        if (!$data) {
            self::flash('error', ['The import preview expired. Upload the file again.']);
            self::back();
        }
        delete_transient(self::key('data'));
        $result = self::apply($data, !empty($_POST['keep_status']), !empty($_POST['settings']));
        self::flash(isset($result['error']) ? 'error' : 'success', $result['lines']);
        self::back();
    }

    /** Writes the import in one transaction. */
    public static function apply(array $data, bool $keepStatus, bool $withSettings): array
    {
        global $wpdb;
        $now   = Util::now();
        $count = ['new' => 0, 'replace' => 0, 'skip' => 0];
        $sync  = [];
        $logs  = [];

        Repository::begin();
        try {
            foreach (self::plan($data) as $item) {
                $c      = $item['campaign'];
                $rules  = $c['rules'];
                $fields = $c;
                unset($fields['rules']);
                $count[$item['action']]++;

                if ($item['action'] === 'skip') {
                    $logs[] = [(int) $item['existing']['id'], ['action' => 'skip', 'campaign_code' => $c['campaign_code']]];
                    continue;
                }
                if ($item['action'] === 'new') {
                    if (!$keepStatus) {
                        $fields['status'] = 'draft';
                    }
                    $id = Repository::insert('campaigns', $fields + ['created_by' => get_current_user_id(), 'created_at' => $now, 'updated_at' => $now]);
                    if (!$id) {
                        throw new \RuntimeException('Could not create program ' . $c['campaign_code'] . ': ' . $wpdb->last_error);
                    }
                } else {
                    $id = (int) $item['existing']['id'];
                    if (!$keepStatus) {
                        $fields['status'] = $item['existing']['status'];
                    }
                    if (!Repository::update('campaigns', $fields + ['updated_at' => $now], ['id' => $id])) {
                        throw new \RuntimeException('Could not update program ' . $c['campaign_code'] . ': ' . $wpdb->last_error);
                    }
                    Repository::delete('matrix_rules', ['campaign_id' => $id]);
                }
                foreach ($rules as $rule) {
                    if (!Repository::insert('matrix_rules', $rule + ['campaign_id' => $id, 'created_at' => $now, 'updated_at' => $now])) {
                        throw new \RuntimeException('Could not save a rule of ' . $c['campaign_code'] . ': ' . $wpdb->last_error);
                    }
                }
                if ($item['action'] === 'replace' && $fields['status'] === 'active') {
                    $sync[] = $id;
                }
                $logs[] = [$id, ['action' => $item['action'], 'campaign_code' => $c['campaign_code'], 'rules' => count($rules), 'status' => $fields['status']]];
            }
            if ($withSettings) {
                foreach ($data['settings'] as $key => $value) {
                    update_option(self::SETTINGS[$key], $value);
                }
            }
            Repository::commit();
        } catch (\Throwable $e) {
            Repository::rollback();
            return ['error' => true, 'lines' => ['Nothing was imported. ' . $e->getMessage()]];
        }

        ProgramPage::ensure_all();
        $source = $data['source_site'] !== '' ? 'Imported from ' . $data['source_site'] : 'Imported';
        foreach ($logs as [$id, $info]) {
            Audit::log('config_import', 'vw_campaigns', $id, null, $info, null, $source);
        }
        foreach ($sync as $id) {
            (new RewardEngine())->sync_all($id);
        }

        $lines = [sprintf('Import finished: %d new, %d replaced, %d skipped (already in use).', $count['new'], $count['replace'], $count['skip'])];
        if ($count['new'] && !$keepStatus) {
            $lines[] = 'New programs were created as Draft. Review them under Campaign & Rules before activating.';
        }
        if ($withSettings && $data['settings']) {
            $lines[] = 'Settings were updated.';
        }
        return ['lines' => $lines];
    }
}
