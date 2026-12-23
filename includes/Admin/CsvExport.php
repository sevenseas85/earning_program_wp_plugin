<?php
namespace Vorwerk\Portal\Admin;

use Vorwerk\Portal\Data\Audit;
use Vorwerk\Portal\Data\Repository;
use Vorwerk\Portal\Engine\RewardEngine;
use Vorwerk\Portal\Support\Util;

/**
 * Report downloads (CSV, UTF-8 with BOM so Excel shows Vietnamese correctly) for Admin and Sale Admin.
 * POST admin-post.php?action=vw_ep_export_csv with dataset, campaign_id, optional studio_id and the nonce.
 */
final class CsvExport
{
    public const ACTION   = 'vw_ep_export_csv';
    public const DATASETS = ['enrollments', 'sales', 'rewards', 'users', 'audit'];

    public static function hooks(): void
    {
        add_action('admin_post_' . self::ACTION, [self::class, 'download']);
    }

    /** Hidden fields for an export form. */
    public static function fields(string $dataset): string
    {
        return '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . '<input type="hidden" name="dataset" value="' . esc_attr($dataset) . '">'
            . wp_nonce_field(self::ACTION, '_wpnonce', false, false);
    }

    public static function download(): void
    {
        if (!current_user_can('vw_export')) {
            wp_die('You do not have permission to export reports.', 403);
        }
        check_admin_referer(self::ACTION);
        $dataset = sanitize_key(wp_unslash($_POST['dataset'] ?? ''));
        if (!in_array($dataset, self::DATASETS, true)) {
            wp_die('Unknown report.', 400);
        }
        $campaign = Repository::campaign((int) ($_POST['campaign_id'] ?? 0)) ?: Repository::default_campaign();
        $studio   = (int) ($_POST['studio_id'] ?? 0) ?: null;
        if (!$campaign && !in_array($dataset, ['users', 'audit'], true)) {
            wp_die('No program is set up.', 404);
        }

        $rows = call_user_func([self::class, $dataset], $campaign ? (int) $campaign['id'] : 0, $studio);
        $name = 'vorwerk-' . $dataset . (in_array($dataset, ['users', 'audit'], true) ? '' : '-' . $campaign['campaign_code'])
            . ($studio ? '-studio' . $studio : '') . '-' . Util::today() . '.csv';
        Audit::log('report.export', 'export', 0, null, [
            'dataset' => $dataset, 'campaign' => $campaign['campaign_code'] ?? null, 'studio_id' => $studio, 'rows' => max(0, count($rows) - 1),
        ]);

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . sanitize_file_name($name) . '"');
        header('X-Content-Type-Options: nosniff');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        foreach ($rows as $row) {
            fputcsv($out, array_map([self::class, 'cell'], $row), ',', '"', '');
        }
        fclose($out);
        exit;
    }

    /** A leading =, +, -, @ (or tab / CR) would run as a formula in a spreadsheet. */
    private static function cell($value): string
    {
        $s = (string) ($value ?? '');
        return preg_match('/^[=+\-@\t\r]/', $s) ? "'" . $s : $s;
    }

    private static function enrollments(int $campaignId, ?int $studio): array
    {
        $list   = Repository::enrollments($campaignId, $studio);
        $people = Repository::profiles_by_id(array_merge(array_column($list, 'advisor_id'), array_column($list, 'studio_id')));
        $sales  = Repository::sales_by_advisor($campaignId);
        $files  = Repository::enrollment_attachments(array_column($list, 'id'));
        $rules  = Repository::rules($campaignId, false);
        $rows   = [['Advisor code', 'Advisor', 'Email', 'Phone', 'Studio', 'Enroll date', 'Contract signed', 'Window ends',
            'TM7 counted', 'Welcome Package', 'Orientation', 'Status', 'Attachments']];
        foreach ($list as $e) {
            $a      = $people[$e['advisor_id']] ?? [];
            $rows[] = [
                $a['advisor_code'] ?? '', $a['full_name'] ?? '', $a['email'] ?? '', $a['phone'] ?? '', $people[$e['studio_id']]['full_name'] ?? '',
                $e['enroll_date'], $e['contract_signed_date'], $e['window_end_date'],
                count(RewardEngine::counted_sales($e, $sales[$e['advisor_id']] ?? [])),
                RewardEngine::welcome_status($e, $rules), $e['orientation_completed'] ? 'yes' : 'no', $e['status'],
                count($files[$e['id']] ?? []),
            ];
        }
        return $rows;
    }

    private static function sales(int $campaignId, ?int $studio): array
    {
        $rows = [['Invoice date', 'Invoice number', 'Serial number', 'Advisor code', 'Advisor', 'Studio', 'Status', 'Counted', 'Recorded at', 'Attachments']];
        $sales  = Repository::sales($campaignId, $studio);
        $people = Repository::profiles_by_id(array_merge(array_column($sales, 'advisor_id'), array_column($sales, 'studio_id')));
        $enr    = Repository::enrollments_by_advisor($campaignId);
        $files  = Repository::sale_attachments(array_column($sales, 'id'));
        foreach ($sales as $s) {
            $a      = $people[$s['advisor_id']] ?? [];
            $rows[] = [
                $s['invoice_date'], $s['invoice_no'], $s['serial_no'], $a['advisor_code'] ?? '', $a['full_name'] ?? '',
                $people[$s['studio_id']]['full_name'] ?? '', $s['status'], RewardEngine::counts($enr[$s['advisor_id']] ?? null, $s) ? 'yes' : 'no',
                $s['created_at'], count($files[$s['id']] ?? []),
            ];
        }
        return $rows;
    }

    private static function rewards(int $campaignId, ?int $studio): array
    {
        $rows = [['Earned', 'Recipient code', 'Recipient', 'Email', 'Role', 'Studio', 'Rule', 'Reward', 'Value (VND)', 'Funded by',
            'Status', 'Delivered', 'Delivery note']];
        foreach (Repository::awards($campaignId, $studio) as $a) {
            $rows[] = [
                substr($a['earned_at'], 0, 10), $a['advisor_code'], $a['recipient_name'], $a['email'],
                $a['role_type'] === 'vw_studio_owner' ? 'Studio Owner' : 'Advisor', $a['studio_name'], $a['rule_label'],
                $a['reward_item_name'], $a['amount_vnd'] === null ? '' : (string) (float) $a['amount_vnd'],
                $a['funded_by'] === 'vvn' ? 'Vorwerk Vietnam' : 'Studio Owner', $a['status'], $a['delivered_at'], $a['delivery_note'],
            ];
        }
        return $rows;
    }

    private static function users(int $campaignId, ?int $studio): array
    {
        $roles = ['vw_admin' => 'Vorwerk Admin', 'vw_sale_admin' => 'Sale Admin', 'vw_studio_owner' => 'Studio Owner', 'vw_advisor' => 'Advisor'];
        $rows  = [['Code', 'Name', 'Role', 'Studio', 'Email', 'Phone', 'Date of birth', 'Join date', 'Status']];
        $list    = Repository::profiles($studio ? ['parent' => $studio] : []);
        $studios = Repository::profiles_by_id(array_column($list, 'parent_studio_id'));
        foreach ($list as $p) {
            $rows[] = [
                $p['advisor_code'], $p['full_name'], $roles[$p['role_type']] ?? $p['role_type'],
                $studios[$p['parent_studio_id']]['full_name'] ?? '',
                $p['email'], $p['phone'], $p['dob'], $p['join_date'], $p['status'],
            ];
        }
        return $rows;
    }

    private static function audit(int $campaignId, ?int $studio): array
    {
        $rows = [['When', 'User', 'Action', 'Table', 'Record', 'Before', 'After', 'Reason', 'IP']];
        foreach (Audit::search('', 1, 20000)['items'] as $a) {
            $rows[] = [
                $a['created_at'], $a['display_name'] ?: '#' . $a['user_id'], $a['action_type'], $a['target_table'], $a['record_id'],
                $a['old_value'], $a['new_value'], $a['reason'], $a['ip_address'],
            ];
        }
        return $rows;
    }
}
