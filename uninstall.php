<?php
/**
 * Uninstall removes roles and settings. Business data (wp_vw_* tables, contract files) is KEPT
 * unless wp-config.php defines VW_EP_DELETE_DATA as true.
 */
defined('WP_UNINSTALL_PLUGIN') || exit;

global $wpdb;
wp_clear_scheduled_hook('vw_ep_daily');
delete_site_transient('vw_ep_github_release');
foreach (['vw_admin', 'vw_sale_admin', 'vw_studio_owner', 'vw_advisor'] as $role) {
    remove_role($role);
}
$admin = get_role('administrator');
if ($admin) {
    $admin->remove_cap('vw_manage');
}
foreach (['vw_ep_db_version', 'vw_ep_portal_page_id', 'vw_ep_serial_pattern', 'vw_ep_notify'] as $option) {
    delete_option($option);
}
if (defined('VW_EP_DELETE_DATA') && VW_EP_DELETE_DATA) {
    foreach ($wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_type = 'vw_program_page'") as $page) {
        wp_delete_post((int) $page, true);
    }
    foreach (['profiles', 'campaigns', 'campaign_enrollments', 'enrollment_attachments', 'matrix_rules', 'sales_ledger', 'reward_awards', 'audit_logs', 'notifications', 'notification_reads', 'sale_attachments'] as $t) {
        $wpdb->query("DROP TABLE IF EXISTS `{$wpdb->prefix}vw_{$t}`");
    }
}
