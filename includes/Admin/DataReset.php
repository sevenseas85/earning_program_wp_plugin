<?php
namespace Vorwerk\Portal\Admin;

use Vorwerk\Portal\Data\Audit;
use Vorwerk\Portal\Data\Repository;
use Vorwerk\Portal\Support\PrivateFiles;

/**
 * Import / Export -> "Clear Advisors and sales data" (Admin only).
 * Deletes every Advisor with their WordPress login, enrollments, contract files, sales, invoice files,
 * rewards and notifications. Studio Owners, Admins, Sale Admins, programs, rules and settings are kept.
 * The audit log is kept and gets one data.clear entry.
 */
final class DataReset
{
    public const ACTION  = 'vw_ep_clear_data';
    public const CONFIRM = 'DELETE';

    /** Tables emptied, in delete order (children first). */
    private const TABLES = ['notification_reads', 'notifications', 'reward_awards', 'sale_attachments', 'sales_ledger',
        'enrollment_attachments', 'campaign_enrollments'];

    public static function hooks(): void
    {
        add_action('admin_post_' . self::ACTION, [self::class, 'clear']);
    }

    /** What would be deleted. */
    public static function counts(): array
    {
        global $wpdb;
        $n = static fn(string $table, string $where = '1=1') => (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Repository::t($table) . " WHERE {$where}");
        return [
            'advisors'         => $n('profiles', "role_type = 'vw_advisor'"),
            'enrollments'      => $n('campaign_enrollments'),
            'contract_files'   => $n('enrollment_attachments'),
            'sales'            => $n('sales_ledger'),
            'invoice_files'    => (int) $wpdb->get_var('SELECT COUNT(DISTINCT stored_path) FROM ' . Repository::t('sale_attachments')),
            'rewards'          => $n('reward_awards'),
            'rewards_delivered' => $n('reward_awards', "status = 'earned' AND delivered_at IS NOT NULL"),
            'notifications'    => $n('notifications'),
        ];
    }

    public static function clear(): void
    {
        global $wpdb;
        if (!current_user_can('vw_manage')) {
            wp_die('You do not have permission to do this.', 403);
        }
        check_admin_referer(self::ACTION);
        if (trim((string) wp_unslash($_POST['confirm'] ?? '')) !== self::CONFIRM) {
            ConfigTransfer::flash('error', ['Nothing was deleted: type ' . self::CONFIRM . ' to confirm.']);
            self::back();
        }
        $reason = mb_substr(sanitize_text_field(wp_unslash($_POST['reason'] ?? '')), 0, 255);
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $counts = self::counts();
        $files  = array_unique(array_merge(
            $wpdb->get_col('SELECT stored_path FROM ' . Repository::t('enrollment_attachments')),
            $wpdb->get_col('SELECT stored_path FROM ' . Repository::t('sale_attachments'))
        ));
        $users = array_map('intval', $wpdb->get_col('SELECT wp_user_id FROM ' . Repository::t('profiles') . " WHERE role_type = 'vw_advisor'"));

        Repository::begin();
        $tables = array_merge(self::TABLES, ['profiles']);
        foreach ($tables as $table) {
            $where = $table === 'profiles' ? " WHERE role_type = 'vw_advisor'" : '';
            if ($wpdb->query('DELETE FROM ' . Repository::t($table) . $where) === false) {
                Repository::rollback();
                ConfigTransfer::flash('error', ["Nothing was deleted: could not clear {$table} ({$wpdb->last_error})."]);
                self::back();
            }
        }
        Repository::commit();

        foreach ($files as $file) {
            PrivateFiles::remove((string) $file);
        }
        // Profiles are gone already, so Plugin::user_deleted has nothing left to do.
        require_once ABSPATH . 'wp-admin/includes/user.php';
        $deleted = 0;
        $kept    = 0;
        foreach ($users as $userId) {
            $user = get_userdata($userId);
            if (!$user) {
                continue;
            }
            $other = array_diff($user->roles, ['vw_advisor']) || user_can($user, 'vw_manage') || user_can($user, 'vw_view_all')
                || user_can($user, 'manage_options');
            if ($other) {
                $user->remove_role('vw_advisor'); // the login is also used for something else
                $kept++;
            } elseif (wp_delete_user($userId)) {
                $deleted++;
            }
        }

        Audit::log('data.clear', 'vw_profiles', 0, $counts, ['wp_users_deleted' => $deleted, 'wp_users_kept' => $kept], null, $reason !== '' ? $reason : null);

        $lines = [sprintf(
            'Deleted: %d Advisors (%d WordPress logins), %d enrollments, %d contract files, %d sales, %d invoice files, %d rewards, %d notifications.',
            $counts['advisors'], $deleted, $counts['enrollments'], $counts['contract_files'], $counts['sales'], $counts['invoice_files'],
            $counts['rewards'], $counts['notifications']
        )];
        if ($kept) {
            $lines[] = "{$kept} login(s) also have another role and were kept; only the Advisor role was removed.";
        }
        ConfigTransfer::flash('ok', $lines);
        self::back();
    }

    private static function back(): void
    {
        wp_safe_redirect(add_query_arg(['page' => ConfigTransfer::PAGE], admin_url('admin.php')));
        exit;
    }
}
