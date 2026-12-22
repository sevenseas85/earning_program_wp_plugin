<?php
namespace Vorwerk\Portal\Api;

use Vorwerk\Portal\Data\Audit;
use Vorwerk\Portal\Data\Repository;
use Vorwerk\Portal\Engine\RewardEngine;
use Vorwerk\Portal\Support\PrivateFiles;
use Vorwerk\Portal\Support\Util;

/** Sales (spec §6): one row = one TM7 serial number. No DELETE: Admin voids. */
final class SalesController extends BaseController
{
    private const MAX_SERIALS = 50;

    public function register(): void
    {
        $this->route('/sales', 'GET', [$this, 'index'], [$this, 'can_view']);
        $this->route('/sales', 'POST', [$this, 'create'], [$this, 'can_create_for']);
        $this->route('/sales/(?P<id>\d+)', 'PATCH', [$this, 'update'], [$this, 'can_manage']);
        $this->route('/sales/(?P<id>\d+)/attachments/(?P<aid>\d+)', 'GET', [$this, 'download'], [$this, 'can_download']);
    }

    /** Invoice files: Admin / Sale Admin, or the Studio Owner of the sale. Advisors never. */
    public function can_download(\WP_REST_Request $r)
    {
        $s = Repository::sale((int) $r['id']);
        return ($s && $this->sees_files($s['studio_id'])) ? true : $this->auth_error();
    }

    private function sees_files(int $studioId): bool
    {
        if ($this->sees_all()) {
            return true;
        }
        $me = $this->owner();
        return $me && $me['id'] === $studioId;
    }

    public function download(\WP_REST_Request $r)
    {
        $a = Repository::sale_attachment((int) $r['aid']);
        if (!$a || $a['sale_id'] !== (int) $r['id'] || !PrivateFiles::send($a)) {
            return $this->error('vw_not_found', 'File not found.', 404);
        }
    }

    /** A Studio Owner may only create sales for its own downline. */
    public function can_create_for(\WP_REST_Request $r)
    {
        if ($this->is_admin()) {
            return true;
        }
        $me      = $this->owner();
        $advisor = Repository::profile((int) $r->get_param('advisor_id'));
        return ($me && $advisor && $advisor['role_type'] === 'vw_advisor' && $advisor['parent_studio_id'] === $me['id']) ? true : $this->auth_error();
    }

    private function present(array $s, array &$names, ?array $files = null): array
    {
        $enrollment = Repository::enrollment_for($s['campaign_id'], $s['advisor_id']);
        $names[$s['advisor_id']] ??= Repository::profile($s['advisor_id'])['full_name'] ?? '';
        return [
            'id' => $s['id'], 'advisor_id' => $s['advisor_id'], 'advisor_name' => $names[$s['advisor_id']], 'studio_id' => $s['studio_id'],
            'invoice_date' => $s['invoice_date'], 'invoice_no' => $s['invoice_no'], 'serial_no' => $s['serial_no'],
            'status' => $s['status'], 'counted' => RewardEngine::counts($enrollment, $s), 'notes' => $s['notes'], 'created_at' => $s['created_at'],
        ] + ($files === null ? [] : ['attachments' => array_map(static fn($a) => ['id' => $a['id'], 'name' => $a['original_name']], $files)]);
    }

    /** Attachments of the listed sales, keyed by sale id; null for a sale whose files the user may not see. */
    private function files_for(array $sales): array
    {
        $all   = $this->sees_all();
        $mine  = $all ? 0 : (int) ($this->owner()['id'] ?? 0);
        $ids   = array_column(array_filter($sales, static fn($s) => $all || ($mine && $s['studio_id'] === $mine)), 'id');
        $files = Repository::sale_attachments($ids);
        $out   = [];
        foreach ($sales as $s) {
            $out[$s['id']] = in_array($s['id'], $ids, true) ? ($files[$s['id']] ?? []) : null;
        }
        return $out;
    }

    public function index(\WP_REST_Request $r)
    {
        $campaign = $this->campaign($r);
        if (is_wp_error($campaign)) {
            return $campaign;
        }
        $studio  = null;
        $advisor = null;
        if ($this->sees_all()) {
            $studio  = (int) $r->get_param('studio_id') ?: null;
            $advisor = (int) $r->get_param('advisor_id') ?: null;
        } else {
            $me = $this->profile();
            if ($me['role_type'] === 'vw_studio_owner') {
                $studio  = $me['id'];
                $advisor = (int) $r->get_param('advisor_id') ?: null;
            } else {
                $advisor = $me['id'];
            }
        }
        $names = [];
        $out   = [];
        $sales = Repository::sales($campaign['id'], $studio, $advisor);
        $files = $this->files_for($sales);
        foreach ($sales as $s) {
            $out[] = $this->present($s, $names, $files[$s['id']]);
        }
        return rest_ensure_response($out);
    }

    private static function serial($value): string
    {
        return strtoupper(trim(sanitize_text_field((string) $value)));
    }

    private static function serial_ok(string $serial): bool
    {
        $pattern = (string) get_option('vw_ep_serial_pattern', '/^[A-Z0-9\-]{4,50}$/');
        $match   = @preg_match($pattern, $serial);
        if ($match === false) {
            $match = preg_match('/^[A-Z0-9\-]{4,50}$/', $serial);
        }
        return $match === 1 && strlen($serial) <= 50;
    }

    public function create(\WP_REST_Request $r)
    {
        if (PrivateFiles::body_too_large()) {
            return $this->error('vw_too_large', sprintf(__('The upload is larger than the server accepts (%s). Attach smaller files.', 'vorwerk-earning-portal'), ini_get('post_max_size')), 413);
        }
        $admin    = $this->is_admin();
        $reason   = $this->reason($r);
        $today    = Util::today();
        $errors   = [];
        $override = [];

        $advisor = Repository::profile((int) $r->get_param('advisor_id'));
        // The sale goes to the program chosen in the form; each program keeps its own records.
        // Studio Owners may pick only a live enrollment; Admin may name any (to correct history).
        // Without a program, an Advisor in exactly one live program gets that one (older clients).
        $asked      = (int) $r->get_param('campaign_id');
        $enrollment = null;
        if ($advisor && $asked) {
            $enrollment = Repository::enrollment_for($asked, $advisor['id']);
            if ($enrollment && !$admin && $enrollment['status'] === 'inactive') {
                $enrollment = null;
            }
        } elseif ($advisor) {
            $live       = Repository::live_enrollments_of($advisor['id']);
            $enrollment = count($live) === 1 ? $live[0] : null;
            if (count($live) > 1) {
                return $this->invalid([__('Choose a program for this sale.', 'vorwerk-earning-portal')]);
            }
        }
        $campaign   = $enrollment ? Repository::campaign($enrollment['campaign_id']) : null;
        if (!$campaign || $campaign['status'] === 'draft') {
            return $this->invalid([__('Choose an enrolled Advisor.', 'vorwerk-earning-portal')]);
        }
        if ($enrollment['status'] === 'inactive') {
            $override[] = __('This enrollment is inactive.', 'vorwerk-earning-portal');
        }
        if ($advisor['status'] !== 'active') {
            $override[] = __('This Advisor is not active.', 'vorwerk-earning-portal');
        }

        $date    = Util::date($r->get_param('invoice_date'));
        $invoice = trim(sanitize_text_field((string) $r->get_param('invoice_no')));
        $notes   = mb_substr(sanitize_text_field((string) $r->get_param('notes')), 0, 255);
        $raw     = $r->get_param('serials') ?? [$r->get_param('serial_no')];
        $raw     = is_array($raw) ? $raw : preg_split('/[\r\n,;]+/', (string) $raw);
        $serials = array_values(array_filter(array_map([self::class, 'serial'], $raw), 'strlen'));

        if (!$date || $date > $today) {
            $errors[] = __('Invoice date is required and cannot be in the future.', 'vorwerk-earning-portal');
        }
        if ($invoice === '' || strlen($invoice) > 50) {
            $errors[] = __('Invoice number is required (up to 50 characters).', 'vorwerk-earning-portal');
        }
        if (!$serials || count($serials) > self::MAX_SERIALS) {
            $errors[] = sprintf(__('Enter between 1 and %d serial numbers.', 'vorwerk-earning-portal'), self::MAX_SERIALS);
        }
        if (count($serials) !== count(array_unique($serials))) {
            $errors[] = __('The same serial number is listed twice.', 'vorwerk-earning-portal');
        }
        $taken = false;
        foreach (array_unique($serials) as $serial) {
            if (!self::serial_ok($serial)) {
                $errors[] = sprintf(__('Serial number %s has an invalid format.', 'vorwerk-earning-portal'), $serial);
            } elseif (Repository::serial_exists($campaign['id'], $serial)) {
                $errors[] = sprintf(__('Serial number %s has already been recorded in this program.', 'vorwerk-earning-portal'), $serial);
                $taken    = true;
            }
        }

        // The invoice file is required; Admin may save without one by giving a reason.
        $files = PrivateFiles::normalise($_FILES['attachments'] ?? null);
        if (!$files) {
            $missing = __('Attach at least one invoice file (PDF, JPG or PNG).', 'vorwerk-earning-portal');
            if ($admin) {
                $override[] = $missing;
            } else {
                $errors[] = $missing;
            }
        }
        $errors = array_merge($errors, PrivateFiles::validate($files));

        // Entry closes with the campaign lock and the Advisor's window; Admin can still record with a reason.
        if ($campaign['status'] !== 'active' || ($campaign['lock_date'] && Util::now() >= $campaign['lock_date'])) {
            $override[] = __('Sales entry is locked for this campaign.', 'vorwerk-earning-portal');
        }
        if ($override && !($admin && $reason !== '')) {
            $errors = array_merge($errors, $override, $admin ? [__('Give a reason to override.', 'vorwerk-earning-portal')] : []);
        }
        if ($errors) {
            return $taken ? $this->error('vw_duplicate', implode(' ', $errors), 409, $errors) : $this->invalid($errors);
        }
        // Saved either way; the person is told when it will not count toward rewards.
        $warnings = [];
        if ($date < $enrollment['enroll_date'] || $date > $enrollment['window_end_date']) {
            $warnings[] = sprintf(
                __("This invoice date is outside the Advisor's window (%1\$s to %2\$s). The sale is saved but does not count toward rewards.", 'vorwerk-earning-portal'),
                \Vorwerk\Portal\Support\Util::human_date($enrollment['enroll_date']),
                \Vorwerk\Portal\Support\Util::human_date($enrollment['window_end_date'])
            );
        }
        if ($r->get_param('dry_run')) {
            return rest_ensure_response(['ok' => true, 'warnings' => $warnings, 'advisor_name' => $advisor['full_name'], 'campaign_name' => $campaign['campaign_name'], 'invoice_date' => $date, 'invoice_no' => $invoice, 'serials' => $serials,
                'files' => array_map(static fn($f) => sanitize_file_name((string) $f['name']), $files)]);
        }

        $now = Util::now();
        $ids = [];
        Repository::begin();
        foreach ($serials as $serial) {
            $id = Repository::insert('sales_ledger', [
                'campaign_id' => $campaign['id'], 'advisor_id' => $advisor['id'], 'studio_id' => $enrollment['studio_id'],
                'invoice_date' => $date, 'invoice_no' => $invoice, 'serial_no' => $serial, 'notes' => $notes !== '' ? $notes : null,
                'created_by' => get_current_user_id(), 'created_at' => $now, 'updated_at' => $now,
            ]);
            if (!$id) {
                Repository::rollback();
                return $this->error('vw_duplicate', sprintf(__('Serial number %s could not be saved (already recorded?). Nothing was saved.', 'vorwerk-earning-portal'), $serial), 409);
            }
            $ids[] = $id;
            Audit::log('sales.create', 'vw_sales_ledger', $id, null,
                ['advisor_id' => $advisor['id'], 'invoice_date' => $date, 'invoice_no' => $invoice, 'serial_no' => $serial], null, $reason);
        }
        // Each file is stored once and linked to every sale row of this invoice.
        $stored = [];
        foreach ($files as $file) {
            $row = PrivateFiles::store($file);
            $ok  = (bool) $row;
            if ($row) {
                $stored[] = $row['stored_path'];
                foreach ($ids as $saleId) {
                    $ok = $ok && Repository::insert('sale_attachments', $row + ['sale_id' => $saleId, 'uploaded_by' => get_current_user_id(), 'created_at' => $now]);
                }
            }
            if (!$ok) {
                Repository::rollback();
                array_map([PrivateFiles::class, 'remove'], $stored);
                return $this->error('vw_files', __('The attachments could not be saved.', 'vorwerk-earning-portal'), 500);
            }
            Audit::log('sales.attachment', 'vw_sales_ledger', $ids[0], null, ['name' => $row['original_name'], 'sha256' => $row['sha256'], 'sales' => $ids], null, $reason);
        }
        Repository::commit();
        (new RewardEngine())->sync_advisor($campaign['id'], $advisor['id']);

        return rest_ensure_response(['created' => count($ids), 'ids' => $ids, 'warnings' => $warnings]);
    }

    /** Admin correction or void / restore. */
    public function update(\WP_REST_Request $r)
    {
        $s = Repository::sale((int) $r['id']);
        if (!$s) {
            return $this->error('vw_not_found', 'Sale not found.', 404);
        }
        $reason = $this->reason($r);
        if ($reason === '') {
            return $this->invalid(['A reason is required for every change.']);
        }
        $errors = [];
        $data   = [];
        if ($r->has_param('status')) {
            $data['status'] = (string) $r->get_param('status');
            if (!in_array($data['status'], ['valid', 'voided'], true)) {
                $errors[] = 'Status must be valid or voided.';
            }
        }
        if ($r->has_param('invoice_date')) {
            $data['invoice_date'] = Util::date($r->get_param('invoice_date'));
            if (!$data['invoice_date'] || $data['invoice_date'] > Util::today()) {
                $errors[] = 'Invoice date must be a valid date, not in the future.';
            }
        }
        if ($r->has_param('invoice_no')) {
            $data['invoice_no'] = trim(sanitize_text_field((string) $r->get_param('invoice_no')));
            if ($data['invoice_no'] === '' || strlen($data['invoice_no']) > 50) {
                $errors[] = __('Invoice number is required (up to 50 characters).', 'vorwerk-earning-portal');
            }
        }
        if ($r->has_param('serial_no')) {
            $data['serial_no'] = self::serial($r->get_param('serial_no'));
            if (!self::serial_ok($data['serial_no'])) {
                $errors[] = 'Serial number has an invalid format.';
            } elseif (Repository::serial_exists($s['campaign_id'], $data['serial_no'], $s['id'])) {
                $errors[] = 'This serial number has already been recorded in this program.';
            }
        }
        if ($r->has_param('notes')) {
            $data['notes'] = mb_substr(sanitize_text_field((string) $r->get_param('notes')), 0, 255) ?: null;
        }
        if ($r->has_param('advisor_id') && (int) $r->get_param('advisor_id') !== $s['advisor_id']) {
            $e = Repository::enrollment_for($s['campaign_id'], (int) $r->get_param('advisor_id'));
            if (!$e) {
                $errors[] = 'The new Advisor is not enrolled.';
            } else {
                $data['advisor_id'] = $e['advisor_id'];
                $data['studio_id']  = $e['studio_id'];
            }
        }
        if ($errors) {
            return $this->invalid($errors);
        }
        if ($data) {
            if (!Repository::update('sales_ledger', $data + ['updated_by' => get_current_user_id(), 'updated_at' => Util::now()], ['id' => $s['id']])) {
                return $this->error('vw_db', 'Could not save the sale.', 409);
            }
            $action = ($data['status'] ?? '') === 'voided' && $s['status'] !== 'voided' ? 'sales.void' : 'sales.update';
            Audit::log($action, 'vw_sales_ledger', $s['id'], array_intersect_key($s, $data), $data, null, $reason);
            $engine = new RewardEngine();
            $engine->sync_advisor($s['campaign_id'], $s['advisor_id']);
            if (isset($data['advisor_id'])) {
                $engine->sync_advisor($s['campaign_id'], $data['advisor_id']);
            }
        }
        $names = [];
        $sale  = Repository::sale($s['id']);
        return rest_ensure_response($this->present($sale, $names, $this->files_for([$sale])[$sale['id']]));
    }
}
