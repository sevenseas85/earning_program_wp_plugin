<?php
namespace Vorwerk\Portal;

use Vorwerk\Portal\Admin\AdminPages;
use Vorwerk\Portal\Api\Router;
use Vorwerk\Portal\Auth\EmailOtpAuth;
use Vorwerk\Portal\Data\Repository;
use Vorwerk\Portal\Database\Schema;
use Vorwerk\Portal\Engine\RewardEngine;
use Vorwerk\Portal\Portal\ProgramPage;
use Vorwerk\Portal\Portal\Shortcode;
use Vorwerk\Portal\Support\GithubUpdater;
use Vorwerk\Portal\Support\L10nFallback;

final class Plugin
{
    public const CRON = 'vw_ep_daily';

    public static function boot(): void
    {
        L10nFallback::hooks();
        add_action('init', static function (): void {
            load_plugin_textdomain('vorwerk-earning-portal', false, dirname(plugin_basename(VW_EP_FILE)) . '/languages');
        }, 1);
        add_action('init', [self::class, 'maybe_upgrade'], 5);
        add_action(self::CRON, [self::class, 'daily']);
        add_action('deleted_user', [self::class, 'user_deleted']);
        Roles::hooks();
        EmailOtpAuth::hooks();
        Router::hooks();
        Shortcode::hooks();
        ProgramPage::hooks();
        if (is_admin()) {
            AdminPages::hooks();
        }
        if (is_admin() || wp_doing_cron()) {
            GithubUpdater::hooks();
        }
    }

    public static function activate(): void
    {
        if (version_compare(PHP_VERSION, '7.4', '<')) {
            wp_die('Vorwerk Earning Portal requires PHP 7.4 or newer.');
        }
        self::install();
        self::ensure_portal_page();
    }

    public static function deactivate(): void
    {
        wp_clear_scheduled_hook(self::CRON);
    }

    public static function maybe_upgrade(): void
    {
        if (get_option('vw_ep_db_version') !== VW_EP_VERSION) {
            self::install();
        }
        if (!wp_next_scheduled(self::CRON)) {
            wp_schedule_event(time() + 60, 'daily', self::CRON);
        }
    }

    private static function install(): void
    {
        $from = get_option('vw_ep_db_version');
        Schema::install();
        if (!Schema::ready()) {
            add_action('admin_notices', static function (): void {
                echo '<div class="notice notice-error"><p>Vorwerk Earning Portal: the database upgrade failed. Check the PHP error log.</p></div>';
            });
            return; // version not recorded, so the next request tries again
        }
        Schema::seed();
        Schema::backfill_delivery();
        if ($from && version_compare($from, '2.3.0', '<')) {
            Schema::set_welcome_cutoff();
        }
        if ($from && version_compare($from, '2.9.0', '<')) {
            Schema::set_jan_enroll_expiry();
        }
        if ($from && version_compare($from, '2.10.0', '<')) {
            Schema::set_jan_fast_track_dates();
            if ($jan = Schema::jan_campaign_id()) {
                (new RewardEngine())->sync_all($jan);
            }
        }
        if ($from && version_compare($from, '2.11.1', '<') && ($special = Schema::special_jan_campaign_id())) {
            Schema::fix_special_jan_windows($special);
            (new RewardEngine())->sync_all($special);
        }
        Roles::install();
        ProgramPage::ensure_all();
        update_option('vw_ep_db_version', VW_EP_VERSION);
    }

    /** Marks finished windows "expired" and keeps awards in line. */
    public static function daily(): void
    {
        foreach (Repository::open_campaigns() as $campaign) {
            (new RewardEngine())->sync_all($campaign['id']);
        }
    }

    /** A WordPress account was deleted: keep the history, but free the email and disable the profile. */
    public static function user_deleted(int $userId): void
    {
        $p = Repository::profile_by_user($userId);
        if (!$p) {
            return;
        }
        if (Repository::has_history($p['id'])) {
            Repository::update('profiles', ['status' => 'inactive', 'email' => null], ['id' => $p['id']]);
        } else {
            Repository::delete('profiles', ['id' => $p['id']]);
        }
    }

    private static function ensure_portal_page(): void
    {
        $id = (int) get_option('vw_ep_portal_page_id');
        if ($id && get_post_status($id) === 'publish') {
            return;
        }
        foreach (get_pages(['post_status' => 'publish']) as $page) {
            if (has_shortcode($page->post_content, 'vorwerk_portal') || has_shortcode($page->post_content, 'vorwerk_dashboard')) {
                update_option('vw_ep_portal_page_id', (int) $page->ID);
                return;
            }
        }
        $id = wp_insert_post([
            'post_title'   => 'Earning Portal',
            'post_name'    => 'earning-portal',
            'post_content' => '[vorwerk_portal]',
            'post_status'  => 'publish',
            'post_type'    => 'page',
        ]);
        if ($id && !is_wp_error($id)) {
            update_option('vw_ep_portal_page_id', (int) $id);
        }
    }
}
