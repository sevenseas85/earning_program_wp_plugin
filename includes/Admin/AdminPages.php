<?php
namespace Vorwerk\Portal\Admin;

use Vorwerk\Portal\Api\Router;
use Vorwerk\Portal\Data\Repository;
use Vorwerk\Portal\Support\PrivateFiles;
use Vorwerk\Portal\Support\Util;

final class AdminPages
{
    private const SCREENS = [
        'vw-earning'     => ['campaign', 'Campaign & Rules'],
        'vw-enrollments' => ['enrollments', 'Enrollments'],
        'vw-sales'       => ['sales', 'Sales'],
        'vw-rewards'     => ['rewards', 'Rewards'],
        'vw-users'       => ['users', 'Users & Hierarchy'],
        'vw-audit'       => ['audit', 'Audit Log'],
        'vw-tools'       => ['tools', 'Import / Export'],
    ];

    public static function hooks(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_enqueue_scripts', [self::class, 'assets']);
        add_action('admin_notices', [self::class, 'storage_notice']);
        ConfigTransfer::hooks();
    }

    /** Enrollment needs a writable private folder; say so before a Studio Owner hits the error. */
    public static function storage_notice(): void
    {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if (isset(self::SCREENS[$page]) && !PrivateFiles::ensure_dir()) {
            echo '<div class="notice notice-error"><p>' . esc_html('Contract uploads will fail: the web server cannot write to ' . PrivateFiles::dir()) . '</p></div>';
        }
    }

    public static function menu(): void
    {
        $cap = 'vw_manage';
        add_menu_page('Vorwerk Earning', 'Vorwerk Earning', $cap, 'vw-earning', [self::class, 'render'], 'dashicons-chart-bar', 58);
        foreach (self::SCREENS as $slug => [, $title]) {
            add_submenu_page('vw-earning', $title, $title, $cap, $slug, [self::class, 'render']);
        }
    }

    public static function assets(): void
    {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if (!isset(self::SCREENS[$page])) {
            return;
        }
        wp_enqueue_style('vw-admin', VW_EP_URL . 'assets/admin.css', [], VW_EP_VERSION . '.' . filemtime(VW_EP_DIR . 'assets/admin.css'));
        wp_enqueue_script('vw-admin', VW_EP_URL . 'assets/admin.js', [], VW_EP_VERSION . '.' . filemtime(VW_EP_DIR . 'assets/admin.js'), true);
        wp_enqueue_script('vw-alpine', 'https://cdn.jsdelivr.net/npm/alpinejs@3.14.1/dist/cdn.min.js', ['vw-admin'], '3.14.1', true);
        wp_localize_script('vw-admin', 'VW_ADMIN', [
            'root'  => esc_url_raw(rest_url(Router::NS . '/')),
            'nonce' => wp_create_nonce('wp_rest'),
            'today' => Util::today(),
            'campaigns' => array_map(static fn($c) => [
                'id' => $c['id'], 'code' => $c['campaign_code'], 'name' => $c['campaign_name'], 'status' => $c['status'],
            ], Repository::campaigns()),
            'campaignId' => Repository::default_campaign()['id'] ?? 0,
        ]);
    }

    public static function render(): void
    {
        if (!current_user_can('vw_manage')) {
            wp_die(esc_html__('You do not have permission to access this page.'));
        }
        $page = sanitize_key(wp_unslash($_GET['page'] ?? 'vw-earning'));
        require VW_EP_DIR . 'templates/admin-' . (self::SCREENS[$page][0] ?? 'campaign') . '.php';
    }
}
