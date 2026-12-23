<?php
namespace Vorwerk\Portal\Api;

use Vorwerk\Portal\Admin\ConfigTransfer;
use Vorwerk\Portal\Data\Audit;
use Vorwerk\Portal\Data\Repository;
use Vorwerk\Portal\Engine\RewardEngine;
use Vorwerk\Portal\Portal\ProgramPage;
use Vorwerk\Portal\Support\Util;

/** wp-admin console API: campaign, rules, users, audit log. Reads: Admin or Sale Admin. Writes: vw_manage. */
final class AdminController extends BaseController
{
    private const ROLES = ['vw_admin', 'vw_sale_admin', 'vw_studio_owner', 'vw_advisor'];
    /** Staff roles work in wp-admin, which stays English. */
    private const STAFF = ['vw_admin', 'vw_sale_admin'];

    public function register(): void
    {
        $m    = [$this, 'can_manage'];
        $view = [$this, 'can_view_all'];
        $this->route('/admin/campaign', 'GET', [$this, 'show_campaign'], $view);
        $this->route('/admin/campaign', 'PATCH', [$this, 'save_campaign'], $m);
        $this->route('/admin/campaigns/copy', 'POST', [$this, 'copy_campaign'], $m);
        $this->route('/admin/rules/(?P<id>\d+)', 'PATCH', [$this, 'save_rule'], $m);
        $this->route('/admin/users', 'GET', [$this, 'users'], $view);
        $this->route('/admin/users', 'POST', [$this, 'create_user'], $m);
        $this->route('/admin/users/(?P<id>\d+)', 'PATCH', [$this, 'update_user'], $m);
        $this->route('/admin/audit', 'GET', [$this, 'audit'], $view);
    }

    // --------------------------------------------------------- campaign, rules

    public function show_campaign(\WP_REST_Request $r)
    {
        $c = $this->campaign($r);
        return is_wp_error($c) ? $c : $this->campaign_payload($c);
    }

    private function campaign_payload(array $c)
    {
        $rules = array_map(static function ($rule) {
            $rule['reward_value']              = (float) $rule['reward_value'];
            $rule['reward_unit_cost_excl_vat'] = $rule['reward_unit_cost_excl_vat'] === null ? null : (float) $rule['reward_unit_cost_excl_vat'];
            return $rule;
        }, Repository::rules($c['id'], false));
        $welcome = array_filter(Repository::awards($c['id'], null, null, 'earned'), static fn($a) => $a['metric_basis'] === 'enrollment');
        return rest_ensure_response(['campaign' => $this->public_campaign($c), 'rules' => $rules, 'welcome_count' => count($welcome),
            'page' => $this->is_admin() ? ProgramPage::admin_info($c['id']) : null]);
    }

    public function save_campaign(\WP_REST_Request $r)
    {
        $c = $this->campaign($r);
        if (is_wp_error($c)) {
            return $c;
        }
        $status = (string) $r->get_param('status');
        $back   = $r->get_param('enroll_backdate_days');
        $back   = ($back === null || $back === '') ? null : $back;
        $cap    = (int) (bool) $r->get_param('window_cap_at_end');
        $strict = (int) (bool) $r->get_param('enroll_period_strict');
        [$dates, $errors] = $this->program_dates($r, (bool) $strict);
        if ($back !== null && (!is_numeric($back) || (int) $back != $back || (int) $back < 0 || (int) $back > 365)) {
            $errors[] = 'Enroll date limit must be a whole number of days between 0 and 365, or empty.';
        }
        if (!in_array($status, ['draft', 'active', 'locked', 'archived'], true)) {
            $errors[] = 'Invalid status.';
        }
        // Without a named, active welcome gift and TM7 rule, early enrollments would be handled wrongly.
        if ($status === 'active' && $c['status'] !== 'active') {
            foreach (Repository::rules($c['id'], false) as $rule) {
                if (($rule['metric_basis'] === 'enrollment' || $rule['reward_category'] === 'tm7_device')
                    && (!$rule['is_active'] || (string) $rule['reward_item_name'] === '')) {
                    $errors[] = 'Before activating the program, name and activate the rule "' . $rule['rule_label'] . '".';
                }
            }
        }
        if ($errors) {
            return $this->invalid($errors);
        }
        $data = $dates + [
            'status' => $status, 'window_cap_at_end' => $cap, 'enroll_backdate_days' => $back === null ? null : (int) $back,
            'enroll_period_strict' => $strict,
        ];
        Repository::update('campaigns', $data + ['updated_at' => Util::now()], ['id' => $c['id']]);
        Audit::log('campaign.update', 'vw_campaigns', $c['id'], array_intersect_key($c, $data), $data, null, $this->reason($r));
        return $this->campaign_payload(Repository::campaign($c['id']));
    }

    /**
     * Name and dates of a program from the request, shared by Save campaign and Copy program.
     * Returns [campaign columns, errors].
     */
    private function program_dates(\WP_REST_Request $r, bool $strict): array
    {
        $name     = trim(sanitize_text_field((string) $r->get_param('name')));
        $start    = Util::date($r->get_param('start_date'));
        $end      = Util::date($r->get_param('end_date'));
        $lock     = Util::date(substr((string) $r->get_param('lock_date'), 0, 10));
        $rawOpen  = trim((string) $r->get_param('enroll_open_date'));
        $rawClose = trim((string) $r->get_param('enroll_close_date'));
        $open     = $rawOpen === '' ? null : Util::date(substr($rawOpen, 0, 10));
        $close    = $rawClose === '' ? null : Util::date(substr($rawClose, 0, 10));
        $errors   = [];
        if ($rawOpen !== '' && !$open) {
            $errors[] = 'Enrollment opens: enter a valid date or leave it empty.';
        }
        if ($rawClose !== '' && !$close) {
            $errors[] = 'Enrollment expires: enter a valid date or leave it empty.';
        }
        if ($open && $close && $close < $open) {
            $errors[] = 'The enrollment expiry date must not be before the enrollment opening date.';
        }
        if ($strict && (!$open || !$close)) {
            $errors[] = 'Set both enrollment dates, or untick "Enforce enrollment period".';
        }
        if ($name === '' || mb_strlen($name) > 255 || !$start || !$end || !$lock) {
            $errors[] = 'Name and all dates are required.';
        } elseif ($end < $start) {
            $errors[] = 'The end date must not be before the start date.';
        }
        return [[
            'campaign_name' => $name, 'start_date' => "{$start} 00:00:00", 'end_date' => "{$end} 23:59:59",
            'lock_date' => "{$lock} 00:00:00", 'enroll_open_date' => $open, 'enroll_close_date' => $close,
        ], $errors];
    }

    /**
     * Copy program: a new Draft program with the source's settings and all of its rules (active and inactive).
     * Each rule takes the dates sent for it, so Admin sets them while copying; nothing else of the source changes.
     */
    public function copy_campaign(\WP_REST_Request $r)
    {
        $source = Repository::campaign((int) $r->get_param('source_id'));
        if (!$source) {
            return $this->error('vw_not_found', 'Program to copy not found.', 404);
        }
        $code   = strtoupper(trim(sanitize_text_field((string) $r->get_param('campaign_code'))));
        [$dates, $errors] = $this->program_dates($r, (bool) $source['enroll_period_strict']);
        if (!preg_match('/^[A-Z0-9][A-Z0-9-]{1,49}$/', $code)) {
            $errors[] = 'Code is required: 2 to 50 capital letters, digits or "-".';
        } elseif (Repository::campaign_by_code($code)) {
            $errors[] = 'Another program already uses this code.';
        }
        $sent = [];
        foreach ((array) $r->get_param('rules') as $row) {
            if (is_array($row) && isset($row['source_rule_id'])) {
                $sent[(int) $row['source_rule_id']] = $row;
            }
        }
        $rules = [];
        foreach (Repository::rules($source['id'], false) as $rule) {
            $row  = array_intersect_key($rule, ConfigTransfer::rule_fields());
            $given = $sent[(int) $rule['id']] ?? null;
            if ($given !== null) {
                foreach (['fixed_window_start', 'fixed_window_end'] as $key) {
                    $raw = trim((string) ($given[$key] ?? ''));
                    $row[$key] = $raw === '' ? null : Util::date($raw);
                    if ($raw !== '' && !$row[$key]) {
                        $errors[] = 'Rule "' . $rule['rule_label'] . '": enter valid dates or leave them empty.';
                    }
                }
            }
            if ($row['fixed_window_start'] && $row['fixed_window_end'] && $row['fixed_window_end'] < $row['fixed_window_start']) {
                $errors[] = 'Rule "' . $rule['rule_label'] . '": the fixed window ends before it starts.';
            }
            $rules[] = $row;
        }
        if ($errors) {
            return $this->invalid(array_values(array_unique($errors)));
        }

        $now = Util::now();
        Repository::begin();
        $id = Repository::insert('campaigns', array_merge(
            array_intersect_key($source, ConfigTransfer::campaign_fields()),
            $dates,
            ['campaign_code' => $code, 'status' => 'draft', 'created_by' => get_current_user_id(), 'created_at' => $now, 'updated_at' => $now]
        ));
        if (!$id) {
            Repository::rollback();
            return $this->error('vw_db', 'Could not create the program.', 409);
        }
        foreach ($rules as $row) {
            if (!Repository::insert('matrix_rules', $row + ['campaign_id' => $id, 'created_at' => $now, 'updated_at' => $now])) {
                Repository::rollback();
                return $this->error('vw_db', 'Could not copy the rule "' . $row['rule_label'] . '".', 409);
            }
        }
        Audit::log('campaign.copy', 'vw_campaigns', $id, null,
            ['source' => $source['campaign_code'], 'campaign_code' => $code, 'rules' => count($rules)], null, $this->reason($r));
        Repository::commit();
        ProgramPage::ensure_all();

        $payload = $this->campaign_payload(Repository::campaign($id))->get_data();
        $payload['programs'] = array_map(static fn($c) => ['id' => $c['id'], 'code' => $c['campaign_code'], 'name' => $c['campaign_name'], 'status' => $c['status']], Repository::campaigns());
        return rest_ensure_response($payload);
    }

    /** Editable parts of a rule (spec §3.3 / §4.1). Structure (role, metric, category) is fixed. */
    public function save_rule(\WP_REST_Request $r)
    {
        $rule = Repository::rule((int) $r['id']);
        if (!$rule) {
            return $this->error('vw_not_found', 'Rule not found.', 404);
        }
        $label = trim(sanitize_text_field((string) $r->get_param('rule_label')));
        $item  = trim(sanitize_text_field((string) $r->get_param('reward_item_name')));
        $value = $r->get_param('reward_value');
        $cost  = $r->get_param('reward_unit_cost_excl_vat');
        $min   = (int) $r->get_param('min_units');
        $win   = $r->get_param('window_days');
        $from  = Util::date($r->get_param('fixed_window_start'));
        $to    = Util::date($r->get_param('fixed_window_end'));
        $units = (int) ($r->get_param('qualifier_min_units') ?? $rule['qualifier_min_units']);
        $errors = [];
        if ($label === '' || mb_strlen($label) > 150) {
            $errors[] = 'Label is required (up to 150 characters).';
        }
        if (!is_numeric($value) || $value < 0 || ($cost !== null && $cost !== '' && (!is_numeric($cost) || $cost < 0))) {
            $errors[] = 'Values must be zero or more.';
        }
        if ($min < 0 || ($rule['metric_basis'] !== 'enrollment' && $min < 1)) {
            $errors[] = 'Threshold must be at least 1.';
        }
        if ($from && $to && $to < $from) {
            $errors[] = 'The fixed window ends before it starts.';
        }
        if ($rule['metric_basis'] === 'active_advisors_count' && $units < 1) {
            $errors[] = 'TM7 per Advisor must be at least 1.';
        }
        if ($r->get_param('is_active') && $item === '') {
            $errors[] = 'Enter the reward / gift name before activating this rule.';
        }
        if ($errors) {
            return $this->invalid($errors);
        }
        $data = [
            'rule_label' => $label, 'reward_item_name' => $item !== '' ? mb_substr($item, 0, 150) : null, 'reward_value' => (float) $value,
            'reward_unit_cost_excl_vat' => ($cost === null || $cost === '') ? null : (float) $cost, 'min_units' => $min,
            'window_days' => ($win === null || $win === '') ? null : max(1, (int) $win), 'fixed_window_start' => $from,
            'fixed_window_end' => $to, 'is_active' => (int) (bool) $r->get_param('is_active'), 'qualifier_min_units' => max(0, $units),
        ];
        Repository::update('matrix_rules', $data + ['updated_at' => Util::now()], ['id' => $rule['id']]);
        Audit::log('rule.update', 'vw_matrix_rules', $rule['id'], array_intersect_key($rule, $data), $data, null, $this->reason($r));
        (new RewardEngine())->sync_all($rule['campaign_id']);
        return $this->campaign_payload(Repository::campaign($rule['campaign_id']));
    }

    // ------------------------------------------------------------------- users

    public function users(\WP_REST_Request $r)
    {
        $filters = ['search' => sanitize_text_field((string) $r->get_param('search'))];
        $role    = (string) $r->get_param('role_type');
        if (in_array($role, self::ROLES, true)) {
            $filters['role_type'] = $role;
        }
        return rest_ensure_response([
            'users'   => array_map([$this, 'public_profile'], Repository::profiles($filters)),
            'studios' => array_map(static fn($s) => ['id' => $s['id'], 'name' => $s['full_name']], Repository::profiles(['role_type' => 'vw_studio_owner'])),
        ]);
    }

    private function is_studio(?int $id): bool
    {
        $p = $id ? Repository::profile($id) : null;
        return $p && $p['role_type'] === 'vw_studio_owner';
    }

    public function create_user(\WP_REST_Request $r)
    {
        $role = (string) $r->get_param('role_type');
        if (!in_array($role, self::ROLES, true)) {
            return $this->invalid(['Invalid role.']);
        }
        $parent = $role === 'vw_advisor' ? (int) $r->get_param('parent_studio_id') : null;
        if ($role === 'vw_advisor' && !$this->is_studio($parent)) {
            return $this->invalid(['Advisors must be assigned to a Studio Owner.']);
        }
        $first = self::name_part($r->get_param('first_name'));
        $last  = self::name_part($r->get_param('last_name'));
        if ($first === '' || $last === '') {
            return $this->invalid(['First and last name are required.']);
        }
        $id = $this->create_member([
            'email' => (string) $r->get_param('email'), 'first_name' => $first, 'last_name' => $last, 'role_type' => $role,
            'phone' => self::phone($r->get_param('phone')), 'code' => (string) $r->get_param('advisor_code'), 'parent' => $parent,
        ]);
        if (is_wp_error($id)) {
            return $id;
        }
        $p = Repository::profile($id);
        wp_new_user_notification($p['wp_user_id'], null, 'user');
        Audit::log('user.create', 'vw_profiles', $id, null, $this->public_profile($p));
        return rest_ensure_response($this->public_profile($p));
    }

    public function update_user(\WP_REST_Request $r)
    {
        $p = Repository::profile((int) $r['id']);
        if (!$p) {
            return $this->error('vw_not_found', 'User not found.', 404);
        }
        $reason = $this->reason($r);
        $errors = $reason === '' ? ['A reason is required for every change.'] : [];

        $role   = (string) ($r->get_param('role_type') ?? $p['role_type']);
        $parent = $role === 'vw_advisor' ? (int) ($r->get_param('parent_studio_id') ?? $p['parent_studio_id']) : null;
        $first  = self::name_part($r->get_param('first_name') ?? $p['first_name']);
        $last   = self::name_part($r->get_param('last_name') ?? $p['last_name']);
        $email  = strtolower(sanitize_email((string) ($r->get_param('email') ?? $p['email'])));
        $phone  = self::phone($r->get_param('phone') ?? $p['phone']);
        $code   = strtoupper(sanitize_text_field((string) ($r->get_param('advisor_code') ?: $p['advisor_code'])));
        $status = (string) ($r->get_param('status') ?? $p['status']);
        $dob    = $r->has_param('dob') ? Util::date($r->get_param('dob')) : $p['dob'];

        if (!in_array($role, self::ROLES, true) || !in_array($status, ['active', 'inactive'], true)) {
            $errors[] = 'Invalid role or status.';
        }
        if ($role !== $p['role_type'] && Repository::has_history($p['id'])) {
            $errors[] = 'The role cannot change once this person has enrollments.';
        }
        if ($role !== 'vw_studio_owner' && $p['role_type'] === 'vw_studio_owner' && Repository::advisors_of($p['id'])) {
            $errors[] = 'Reassign this studio’s Advisors first.';
        }
        if ($role === 'vw_advisor' && (!$this->is_studio($parent) || $parent === $p['id'])) {
            $errors[] = 'Advisors must be assigned to a Studio Owner.';
        }
        if ($first === '' || $last === '') {
            $errors[] = 'First and last name are required.';
        }
        $other = email_exists($email);
        if (!is_email($email) || ($other && (int) $other !== $p['wp_user_id']) || Repository::email_in_use($email, $p['id'])) {
            $errors[] = 'Email is invalid or already used.';
        }
        if (strlen($code) > 50 || Repository::code_exists($code, $p['id'])) {
            $errors[] = 'This code is invalid or already in use.';
        }
        if ($errors) {
            return $this->invalid($errors);
        }

        // All or nothing: a failure half way (for example while moving an Advisor) leaves everything as it was.
        $after = null;
        Repository::begin();
        try {
            $full = self::full_name($first, $last);
            $res  = wp_update_user(['ID' => $p['wp_user_id'], 'first_name' => $first, 'last_name' => $last, 'display_name' => $full, 'user_email' => $email]);
            if (is_wp_error($res)) {
                throw new \RuntimeException($res->get_error_message());
            }
            self::must(Repository::update('profiles', [
                'role_type' => $role, 'parent_studio_id' => $parent, 'first_name' => $first, 'last_name' => $last, 'full_name' => $full,
                'email' => $email, 'phone' => $phone !== '' ? substr($phone, 0, 30) : null, 'advisor_code' => $code, 'dob' => $dob,
                'status' => $status, 'updated_at' => Util::now(),
            ], ['id' => $p['id']]));
            if ($role !== $p['role_type']) {
                (new \WP_User($p['wp_user_id']))->set_role($role);
                update_user_meta($p['wp_user_id'], 'locale', in_array($role, self::STAFF, true) ? 'en_US' : '');
            }
            $after = $this->public_profile(Repository::profile($p['id']));
            Audit::log('user.update', 'vw_profiles', $p['id'], $this->public_profile($p), $after, null, $reason);
            // Moving or (de)activating an Advisor changes which studio counts them.
            if ($role === 'vw_advisor') {
                $this->resettle_advisor($p['id'], $p['parent_studio_id'], $parent);
            }
            Repository::commit();
        } catch (\Throwable $ex) {
            Repository::rollback();
            clean_user_cache($p['wp_user_id']);
            return $this->error('vw_user', 'Nothing was changed. ' . $ex->getMessage(), 500);
        }
        if ($status === 'inactive' && $p['status'] !== 'inactive') {
            \WP_Session_Tokens::get_instance($p['wp_user_id'])->destroy_all();
        }
        return rest_ensure_response($after);
    }

    private static function must(bool $ok): void
    {
        if (!$ok) {
            throw new \RuntimeException('The database refused a change.');
        }
    }

    /** Re-check an Advisor's programs; when the studio changed, their live enrollments, sales and rewards follow them first. */
    private function resettle_advisor(int $advisorId, ?int $from, int $to): void
    {
        $engine = new RewardEngine();
        $moved  = $to !== $from;
        // Every live enrollment follows the Advisor; inactive programs stay with the old studio.
        foreach ($moved ? Repository::live_enrollments_of($advisorId) : [] as $live) {
            self::must(Repository::update('campaign_enrollments', ['studio_id' => $to], ['id' => $live['id']]));
            self::must(Repository::update('sales_ledger', ['studio_id' => $to], ['campaign_id' => $live['campaign_id'], 'advisor_id' => $advisorId]));
            self::must(Repository::update('reward_awards', ['studio_id' => $to], ['campaign_id' => $live['campaign_id'], 'recipient_profile_id' => $advisorId]));
        }
        foreach (Repository::enrollments_of($advisorId) as $e) {
            $engine->sync_advisor($e['campaign_id'], $advisorId);
            if ($moved && $from) {
                $engine->sync_studio($e['campaign_id'], $from);
            }
        }
    }

    // ------------------------------------------------------------------- audit

    public function audit(\WP_REST_Request $r)
    {
        $per = min(100, max(10, (int) ($r->get_param('per_page') ?: 25)));
        $res = Audit::search(sanitize_text_field((string) $r->get_param('search')), max(1, (int) $r->get_param('page')), $per);
        return rest_ensure_response($res + ['per_page' => $per]);
    }
}
