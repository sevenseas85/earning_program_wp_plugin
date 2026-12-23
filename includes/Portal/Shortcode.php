<?php
namespace Vorwerk\Portal\Portal;

use Vorwerk\Portal\Admin\CsvExport;
use Vorwerk\Portal\Api\Router;
use Vorwerk\Portal\Auth\EmailOtpAuth;
use Vorwerk\Portal\Support\Util;

/**
 * The portal renders inside the active theme (Astra owns header, footer, menus, logo, layout).
 * Page content is normal editable blocks; the plugin only supplies:
 *  - [vorwerk_login]  – the sign-in box (guests) or a notice (non-portal accounts)
 *  - [vorwerk_portal] / [vorwerk_dashboard] – the Earning dashboard (Studio Owners / Advisors)
 * Blocks and menu items with the CSS class "vw-guest-only" are hidden once a portal user is signed in.
 */
final class Shortcode
{
    private const DASHBOARD = ['vorwerk_portal', 'vorwerk_dashboard'];
    public const TAGS       = ['vorwerk_portal', 'vorwerk_dashboard', 'vorwerk_login'];

    public static function hooks(): void
    {
        foreach (self::DASHBOARD as $tag) {
            add_shortcode($tag, [self::class, 'render']);
        }
        add_shortcode('vorwerk_login', [self::class, 'render_login']);
        add_action('template_redirect', [self::class, 'prepare_page']);
        add_filter('render_block', [self::class, 'hide_guest_blocks'], 10, 2);
        add_filter('wp_nav_menu_objects', [self::class, 'hide_guest_menu_items']);
    }

    /** guest | portal (Admin, or active Studio Owner / Advisor) | foreign (any other signed-in account). */
    public static function state(): string
    {
        if (!is_user_logged_in()) {
            return 'guest';
        }
        return EmailOtpAuth::portal_role(wp_get_current_user()) !== null ? 'portal' : 'foreign';
    }

    private static function wrap(string $template): string
    {
        self::enqueue();
        ob_start();
        echo '<div class="vw-portal" x-data="vwPortal" x-cloak>';
        require VW_EP_DIR . 'templates/' . $template;
        echo '</div>';
        return (string) ob_get_clean();
    }

    /** [vorwerk_login] */
    public static function render_login(): string
    {
        $state = self::state();
        return $state === 'portal' ? '' : self::wrap($state === 'guest' ? 'login.php' : 'foreign.php');
    }

    /** Pages without [vorwerk_login] also show the sign-in box here. */
    public static function render(): string
    {
        if (self::state() === 'portal') {
            return self::wrap('portal.php');
        }
        $post = get_post();
        if ($post && has_shortcode((string) $post->post_content, 'vorwerk_login')) {
            return '';
        }
        return self::render_login();
    }

    public static function hide_guest_blocks(string $html, array $block): string
    {
        $cls = (string) ($block['attrs']['className'] ?? '');
        if ($cls !== '' && preg_match('/(^|\s)vw-guest-only(\s|$)/', $cls) && !is_admin() && self::state() === 'portal') {
            return '';
        }
        return $html;
    }

    public static function hide_guest_menu_items(array $items): array
    {
        if (self::state() !== 'portal') {
            return $items;
        }
        return array_filter($items, static fn($item) => !in_array('vw-guest-only', (array) $item->classes, true));
    }

    /** True on a singular page whose content holds one of the portal shortcodes. */
    public static function is_portal_page(): bool
    {
        $post = is_singular() ? get_post() : null;
        if (!$post) {
            return false;
        }
        foreach (self::TAGS as $tag) {
            if (has_shortcode((string) $post->post_content, $tag)) {
                return true;
            }
        }
        return false;
    }

    /** Before any output: no-cache headers, assets in <head>, admin bar only for Vorwerk admins. */
    public static function prepare_page(): void
    {
        if (!self::is_portal_page()) {
            return;
        }
        self::no_cache();
        if (!current_user_can('vw_view_all')) {
            add_filter('show_admin_bar', '__return_false');
        }
        add_action('wp_enqueue_scripts', [self::class, 'enqueue']);
    }

    private static function no_cache(): void
    {
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true); // never cache a page that embeds a per-user REST nonce
        }
        if (!headers_sent()) {
            nocache_headers();
        }
    }

    public static function enqueue(): void
    {
        if (wp_script_is('vw-portal', 'enqueued')) {
            return;
        }
        self::no_cache();

        // Load after Astra's stylesheet so the scoped portal styles win ties.
        $deps = wp_style_is('astra-theme-css', 'registered') ? ['astra-theme-css'] : [];
        wp_enqueue_style('vw-portal', VW_EP_URL . 'assets/portal.css', $deps, VW_EP_VERSION . '.' . filemtime(VW_EP_DIR . 'assets/portal.css'));
        wp_enqueue_script('vw-chartjs', VW_EP_URL . 'assets/vendor/chart-4.4.1.umd.min.js', [], '4.4.1', true);
        wp_enqueue_script('vw-portal', VW_EP_URL . 'assets/portal.js', ['vw-chartjs'], VW_EP_VERSION . '.' . filemtime(VW_EP_DIR . 'assets/portal.js'), true);
        // Alpine must start after portal.js has registered its component.
        wp_enqueue_script('vw-alpine', VW_EP_URL . 'assets/vendor/alpine-3.14.1.min.js', ['vw-portal'], '3.14.1', true);
        wp_localize_script('vw-portal', 'VW_PORTAL', [
            'root'     => esc_url_raw(rest_url(Router::NS . '/')),
            'nonce'    => wp_create_nonce('wp_rest'),
            'state'    => self::state(),
            'adminUrl' => current_user_can('vw_view_all') ? admin_url() : '',
            // CSV downloads for Admin / Sale Admin (Records tab).
            'export'   => current_user_can('vw_export') && self::state() === 'portal' ? [
                'url' => admin_url('admin-post.php'), 'action' => CsvExport::ACTION, 'nonce' => wp_create_nonce(CsvExport::ACTION),
            ] : null,
            'i18n'     => Strings::js(),
        ]);
    }
}
