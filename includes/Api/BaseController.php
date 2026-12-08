<?php
namespace Vorwerk\Portal\Api;

use Vorwerk\Portal\Data\Repository;
use Vorwerk\Portal\Support\Util;

/**
 * Shared permissions and helpers. "Admin" = vw_manage capability (may change data); "staff" = Admin or
 * Sale Admin (vw_view_all, read-only, every studio). Portal users are identified by their own
 * wp_vw_profiles row; studio ids sent by a Studio Owner are never trusted.
 */
abstract class BaseController
{
    abstract public function register(): void;

    /** @param callable|string $permission */
    protected function route(string $path, string $method, callable $cb, $permission): void
    {
        register_rest_route(Router::NS, $path, ['methods' => $method, 'callback' => $cb, 'permission_callback' => $permission]);
    }

    protected function error(string $code, string $message, int $status = 400, array $errors = []): \WP_Error
    {
        return new \WP_Error($code, $message, ['status' => $status] + ($errors ? ['errors' => array_values($errors)] : []));
    }

    protected function invalid(array $errors): \WP_Error
    {
        return $this->error('vw_invalid', implode(' ', $errors), 422, $errors);
    }

    protected function auth_error(): \WP_Error
    {
        return is_user_logged_in()
            ? $this->error('vw_forbidden', __('You do not have access to this resource.', 'vorwerk-earning-portal'), 403)
            : $this->error('vw_auth', __('Authentication required.', 'vorwerk-earning-portal'), 401);
    }

    // ------------------------------------------------------------- identities

    /** May change data. */
    protected function is_admin(): bool
    {
        return current_user_can('vw_manage');
    }

    /** May read every studio: Admin or Sale Admin. */
    protected function sees_all(): bool
    {
        return current_user_can('vw_view_all');
    }

    /** Active Studio Owner / Advisor profile of the current user. */
    protected function profile(): ?array
    {
        if (!is_user_logged_in()) {
            return null;
        }
        $p = Repository::profile_by_user(get_current_user_id());
        return ($p && $p['status'] === 'active' && in_array($p['role_type'], ['vw_studio_owner', 'vw_advisor'], true)) ? $p : null;
    }

    protected function owner(): ?array
    {
        $p = $this->profile();
        return $p && $p['role_type'] === 'vw_studio_owner' ? $p : null;
    }

    /** May the current user see data of this advisor (given the studio it belongs to)? */
    protected function may_view(int $studioId, int $advisorId): bool
    {
        if ($this->sees_all()) {
            return true;
        }
        $me = $this->profile();
        if (!$me) {
            return false;
        }
        return $me['role_type'] === 'vw_studio_owner' ? $me['id'] === $studioId : $me['id'] === $advisorId;
    }

    // ----------------------------------------------------- permission callbacks

    public function can_view()
    {
        return ($this->sees_all() || $this->profile()) ? true : $this->auth_error();
    }

    /** Read-only staff screens: Admin or Sale Admin. */
    public function can_view_all()
    {
        return $this->sees_all() ? true : $this->auth_error();
    }

    /** Create actions: Admin or Studio Owner. */
    public function can_create()
    {
        return ($this->is_admin() || $this->owner()) ? true : $this->auth_error();
    }

    public function can_manage()
    {
        return $this->is_admin() ? true : $this->auth_error();
    }

    // ------------------------------------------------------------------ shared

    /**
     * The program named by campaign_id, else the default one. Draft and archived programs are staff only.
     *
     * @return array|\WP_Error
     */
    protected function campaign(?\WP_REST_Request $r = null)
    {
        $id = $r ? (int) $r->get_param('campaign_id') : 0;
        $c  = $id ? Repository::campaign($id) : Repository::default_campaign();
        if ($c && !$this->sees_all() && in_array($c['status'], ['draft', 'archived'], true)) {
            $c = null;
        }
        return $c ?? $this->error('vw_campaign', 'No campaign is set up.', 404);
    }

    protected function reason(\WP_REST_Request $r): string
    {
        return mb_substr(sanitize_text_field((string) $r->get_param('reason')), 0, 255);
    }

    protected function public_profile(array $p): array
    {
        return [
            'id' => $p['id'], 'name' => $p['full_name'], 'first_name' => $p['first_name'], 'last_name' => $p['last_name'],
            'email' => (string) $p['email'], 'phone' => (string) $p['phone'], 'dob' => $p['dob'], 'join_date' => $p['join_date'],
            'advisor_code' => $p['advisor_code'], 'role_type' => $p['role_type'], 'status' => $p['status'],
            'parent_studio_id' => $p['parent_studio_id'],
        ];
    }

    protected function public_campaign(array $c): array
    {
        return [
            'id' => $c['id'], 'code' => $c['campaign_code'], 'name' => $c['campaign_name'], 'status' => $c['status'],
            'start_date' => substr($c['start_date'], 0, 10), 'end_date' => substr($c['end_date'], 0, 10),
            'enroll_open_date' => $c['enroll_open_date'], 'enroll_close_date' => $c['enroll_close_date'], 'lock_date' => $c['lock_date'],
            'enroll_period_strict' => $c['enroll_period_strict'],
            'window_cap_at_end' => (int) ($c['window_cap_at_end'] ?? 0),
            'enroll_backdate_days' => isset($c['enroll_backdate_days']) ? (int) $c['enroll_backdate_days'] : null,
        ];
    }

    protected static function phone($value): string
    {
        return preg_replace('/[\s.\-()]/', '', sanitize_text_field((string) $value));
    }

    protected static function name_part($value): string
    {
        return trim(sanitize_text_field((string) $value));
    }

    /** Vietnamese order: family name first. */
    protected static function full_name(string $first, string $last): string
    {
        return trim("{$last} {$first}");
    }

    /**
     * Create a WP user + profile. Returns the profile id or WP_Error. The caller sends the
     * "set your password" email (after any transaction has committed).
     * @param array{email:string,first_name:string,last_name:string,role_type:string,phone?:string,code?:string,parent?:?int,dob?:?string,join_date?:?string} $d
     */
    protected function create_member(array $d)
    {
        $email = sanitize_email($d['email']);
        if (!is_email($email)) {
            return $this->error('vw_email', __('A valid email address is required.', 'vorwerk-earning-portal'), 422);
        }
        if (email_exists($email) || username_exists($email) || Repository::email_in_use($email)) {
            return $this->error('vw_email_taken', __('This email address is already registered.', 'vorwerk-earning-portal'), 409);
        }
        $code = strtoupper(sanitize_text_field($d['code'] ?? ''));
        $code = $code !== '' ? $code : Repository::next_code(['vw_studio_owner' => 'STU', 'vw_admin' => 'ADM', 'vw_sale_admin' => 'SAL'][$d['role_type']] ?? 'ADV');
        if (strlen($code) > 50 || Repository::code_exists($code)) {
            return $this->error('vw_code', __('This advisor code is invalid or already in use.', 'vorwerk-earning-portal'), 409);
        }

        $first = self::name_part($d['first_name']);
        $last  = self::name_part($d['last_name']);
        $full  = self::full_name($first, $last);
        $uid   = wp_insert_user([
            'user_login' => $email, 'user_email' => $email, 'user_pass' => wp_generate_password(32),
            'first_name' => $first, 'last_name' => $last, 'display_name' => $full ?: $email, 'role' => $d['role_type'],
        ]);
        if (is_wp_error($uid)) {
            return $this->error('vw_user', $uid->get_error_message());
        }

        if (in_array($d['role_type'], ['vw_admin', 'vw_sale_admin'], true)) {
            update_user_meta($uid, 'locale', 'en_US'); // wp-admin stays English
        }

        $now = Util::now();
        $id  = Repository::insert('profiles', [
            'wp_user_id' => $uid, 'role_type' => $d['role_type'],
            'parent_studio_id' => $d['role_type'] === 'vw_advisor' ? ($d['parent'] ?? null) : null,
            'advisor_code' => $code, 'first_name' => $first, 'last_name' => $last, 'full_name' => $full,
            'dob' => $d['dob'] ?? null, 'email' => $email, 'phone' => ($d['phone'] ?? '') !== '' ? substr($d['phone'], 0, 30) : null,
            'join_date' => $d['join_date'] ?? Util::today(), 'status' => 'active', 'created_by' => get_current_user_id(),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        if (!$id) {
            $this->delete_wp_user((int) $uid);
            return $this->error('vw_db', __('Could not save the profile.', 'vorwerk-earning-portal'), 500);
        }
        return $id;
    }

    protected function delete_wp_user(int $userId): void
    {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        clean_user_cache($userId);
        if (get_userdata($userId)) {
            wp_delete_user($userId);
        }
    }
}
