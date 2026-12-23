<?php
namespace Vorwerk\Portal;

use Vorwerk\Portal\Support\Util;

/**
 * vw_manage   Vorwerk Admin: everything, the only capability that may change data.
 * vw_view_all Sale Admin: read-only view of every studio (wp-admin and portal).
 * vw_export   Download CSV reports.
 * Anyone with vw_manage also has vw_view_all and vw_export (see grant_staff_caps).
 */
final class Roles
{
    public const PORTAL_ROLES = ['vw_studio_owner', 'vw_advisor'];

    public static function install(): void
    {
        add_role('vw_admin', 'Vorwerk Admin', ['read' => true, 'vw_manage' => true, 'upload_files' => true]);
        add_role('vw_studio_owner', 'Vorwerk Studio Owner', ['read' => true, 'vw_portal' => true, 'vw_studio_manage' => true]);
        add_role('vw_advisor', 'Vorwerk Advisor', ['read' => true, 'vw_portal' => true]);
        add_role('vw_sale_admin', 'Vorwerk Sale Admin', ['read' => true, 'vw_view_all' => true, 'vw_export' => true]);

        // Images for the program pages; add_role() leaves a role that already exists as it was.
        $vorwerk = get_role('vw_admin');
        if ($vorwerk) {
            $vorwerk->add_cap('upload_files');
        }
        $admin = get_role('administrator');
        if ($admin) {
            $admin->add_cap('vw_manage');
        }
    }

    public static function hooks(): void
    {
        add_filter('user_has_cap', [self::class, 'grant_staff_caps']);
        add_action('admin_init', [self::class, 'block_wp_admin']);
        add_filter('show_admin_bar', [self::class, 'admin_bar']);
        add_filter('login_redirect', [self::class, 'login_redirect'], 10, 3);
    }

    /** Whoever may change everything may also view and export everything. */
    public static function grant_staff_caps(array $caps): array
    {
        if (!empty($caps['vw_manage'])) {
            $caps['vw_view_all'] = true;
            $caps['vw_export']   = true;
        }
        return $caps;
    }

    /** Admin or Sale Admin: sees every studio. */
    public static function sees_all(?\WP_User $user = null): bool
    {
        $user = $user ?: wp_get_current_user();
        return $user && $user->exists() && user_can($user, 'vw_view_all');
    }

    public static function is_portal_user(?\WP_User $user = null): bool
    {
        $user = $user ?: wp_get_current_user();
        return $user && $user->exists() && array_intersect(self::PORTAL_ROLES, (array) $user->roles)
            && !user_can($user, 'vw_view_all') && !user_can($user, 'manage_options');
    }

    /** Studio owners / advisors never see wp-admin. */
    public static function block_wp_admin(): void
    {
        if (wp_doing_ajax() || !self::is_portal_user()) {
            return;
        }
        wp_safe_redirect(Util::portal_url());
        exit;
    }

    public static function admin_bar($show)
    {
        return self::is_portal_user() ? false : $show;
    }

    public static function login_redirect($redirect, $requested, $user)
    {
        if ($user instanceof \WP_User && self::is_portal_user($user)) {
            return Util::portal_url();
        }
        return $redirect;
    }
}
