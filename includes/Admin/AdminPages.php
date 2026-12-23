<?php
namespace Vorwerk\Portal\Admin;

use Vorwerk\Portal\Api\Router;
use Vorwerk\Portal\Data\Repository;
use Vorwerk\Portal\Portal\ProgramPage;
use Vorwerk\Portal\Support\PrivateFiles;
use Vorwerk\Portal\Support\Util;

final class AdminPages
{
    /** slug => [template, title, capability]. vw_view_all screens are read-only for a Sale Admin. */
    private const SCREENS = [
        'vw-earning'       => ['campaign', 'Campaign & Rules', 'vw_view_all'],
        'vw-enrollments'   => ['enrollments', 'Enrollments', 'vw_view_all'],
        'vw-sales'         => ['sales', 'Sales', 'vw_view_all'],
        'vw-rewards'       => ['rewards', 'Rewards', 'vw_view_all'],
        'vw-users'         => ['users', 'Users & Hierarchy', 'vw_view_all'],
        'vw-notifications' => ['notifications', 'Notifications', 'vw_view_all'],
        'vw-audit'         => ['audit', 'Audit Log', 'vw_view_all'],
        'vw-tools'         => ['tools', 'Import / Export', 'vw_manage'],
    ];

    public static function hooks(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_filter('parent_file', [self::class, 'highlight']);
        add_action('admin_enqueue_scripts', [self::class, 'assets']);
        add_action('admin_notices', [self::class, 'storage_notice']);
        ConfigTransfer::hooks();
        DataReset::hooks();
        CsvExport::hooks();
    }

    /** Enrollment needs a writable private folder; say so before a Studio Owner hits the error. */
    public static function storage_notice(): void
    {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if (isset(self::SCREENS[$page]) && current_user_can('vw_manage') && !PrivateFiles::ensure_dir()) {
            echo '<div class="notice notice-error"><p>' . esc_html('Contract uploads will fail: the web server cannot write to ' . PrivateFiles::dir()) . '</p></div>';
        }
    }

    public static function menu(): void
    {
        add_menu_page('Vorwerk Earning', 'Vorwerk Earning', 'vw_view_all', 'vw-earning', [self::class, 'render'], 'dashicons-chart-bar', 58);
        foreach (self::SCREENS as $slug => [, $title, $cap]) {
            add_submenu_page('vw-earning', $title, $title, $cap, $slug, [self::class, 'render']);
        }
        add_submenu_page('vw-earning', 'Program pages', 'Program pages', 'vw_manage', 'edit.php?post_type=' . ProgramPage::TYPE, '', 1);
    }

    /** Keep the Vorwerk Earning menu open while a program page is edited. */
    public static function highlight($parent)
    {
        global $submenu_file, $typenow;
        if ($typenow === ProgramPage::TYPE) {
            $submenu_file = 'edit.php?post_type=' . ProgramPage::TYPE;
            return 'vw-earning';
        }
        return $parent;
    }

    public static function assets(): void
    {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if (!isset(self::SCREENS[$page]) || !current_user_can(self::SCREENS[$page][2])) {
            return;
        }
        wp_enqueue_style('vw-admin', VW_EP_URL . 'assets/admin.css', [], VW_EP_VERSION . '.' . filemtime(VW_EP_DIR . 'assets/admin.css'));
        wp_enqueue_script('vw-admin', VW_EP_URL . 'assets/admin.js', [], VW_EP_VERSION . '.' . filemtime(VW_EP_DIR . 'assets/admin.js'), true);
        wp_enqueue_script('vw-alpine', VW_EP_URL . 'assets/vendor/alpine-3.14.1.min.js', ['vw-admin'], '3.14.1', true);
        wp_localize_script('vw-admin', 'VW_ADMIN', [
            'root'  => esc_url_raw(rest_url(Router::NS . '/')),
            'nonce' => wp_create_nonce('wp_rest'),
            'today' => Util::today(),
            'campaigns' => array_map(static fn($c) => [
                'id' => $c['id'], 'code' => $c['campaign_code'], 'name' => $c['campaign_name'], 'status' => $c['status'],
            ], Repository::campaigns()),
            'campaignId' => Repository::default_campaign()['id'] ?? 0,
            'canManage'  => current_user_can('vw_manage'), // false: Sale Admin, every screen read-only
        ]);
    }

    public static function render(): void
    {
        $page   = sanitize_key(wp_unslash($_GET['page'] ?? 'vw-earning'));
        $screen = self::SCREENS[$page] ?? self::SCREENS['vw-earning'];
        if (!current_user_can($screen[2])) {
            wp_die(esc_html__('You do not have permission to access this page.'));
        }
        $readonly = !current_user_can('vw_manage');
        require VW_EP_DIR . 'templates/admin-' . $screen[0] . '.php';
    }

    /** "Export CSV" button for a report; the program (and studio) come from the Alpine component. */
    public static function export_button(string $dataset, bool $scoped = true): void
    {
        if (!current_user_can('vw_export')) {
            return;
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="vw-export">'
            . CsvExport::fields($dataset)
            . ($scoped ? '<input type="hidden" name="campaign_id" :value="campaignId">' : '')
            . '<button class="button">Export CSV</button></form>';
    }
}
