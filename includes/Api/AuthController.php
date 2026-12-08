<?php
namespace Vorwerk\Portal\Api;

use Vorwerk\Portal\Auth\EmailOtpAuth;
use Vorwerk\Portal\Data\Audit;

final class AuthController extends BaseController
{
    public function register(): void
    {
        // Public by design: these establish identity. Brute force is limited inside EmailOtpAuth.
        $this->route('/auth/login', 'POST', [$this, 'login'], '__return_true');
        $this->route('/auth/verify-otp', 'POST', [$this, 'verify'], '__return_true');
        $this->route('/auth/resend-otp', 'POST', [$this, 'resend'], '__return_true');
        $this->route('/auth/logout', 'POST', [$this, 'logout'], 'is_user_logged_in');
        $this->route('/auth/change-password', 'POST', [$this, 'change_password'], 'is_user_logged_in');
    }

    public function login(\WP_REST_Request $r)
    {
        $res = EmailOtpAuth::start((string) $r->get_param('identifier'), (string) $r->get_param('password'));
        return is_wp_error($res) ? $res : rest_ensure_response($res);
    }

    public function verify(\WP_REST_Request $r)
    {
        $res = EmailOtpAuth::verify((string) $r->get_param('challenge_token'), (string) $r->get_param('code'));
        return is_wp_error($res) ? $res : rest_ensure_response($res);
    }

    public function resend(\WP_REST_Request $r)
    {
        $res = EmailOtpAuth::resend((string) $r->get_param('challenge_token'));
        return is_wp_error($res) ? $res : rest_ensure_response($res);
    }

    public function logout()
    {
        wp_logout();
        return rest_ensure_response(['ok' => true]);
    }

    private const PW_MAX_FAILS = 5;
    private const PW_LOCK_SECONDS = 900;

    /** Signed-in portal user changes their own password. Needs the current password. */
    public function change_password(\WP_REST_Request $r)
    {
        $user = wp_get_current_user();
        if (!$user->exists() || EmailOtpAuth::portal_role($user) === null) {
            return $this->error('vw_forbidden', __('Invalid credentials or inactive account.', 'vorwerk-earning-portal'), 403);
        }

        $key   = 'vw_ep_pw_' . $user->ID;
        $fails = (int) get_transient($key);
        if ($fails >= self::PW_MAX_FAILS) {
            return $this->error('vw_locked', __('Too many attempts. Try again in 15 minutes.', 'vorwerk-earning-portal'), 429);
        }

        $current = (string) $r->get_param('current');
        $new     = (string) $r->get_param('new');
        $confirm = (string) $r->get_param('confirm');

        if (!wp_check_password($current, $user->user_pass, $user->ID)) {
            set_transient($key, $fails + 1, self::PW_LOCK_SECONDS);
            return $this->error('vw_bad_password', __('Your current password is not correct.', 'vorwerk-earning-portal'), 403);
        }
        if (strlen($new) < 8) {
            return $this->invalid([__('The new password must be at least 8 characters.', 'vorwerk-earning-portal')]);
        }
        if ($new !== $confirm) {
            return $this->invalid([__('The new passwords do not match.', 'vorwerk-earning-portal')]);
        }
        if ($new === $current) {
            return $this->invalid([__('The new password must be different from the current one.', 'vorwerk-earning-portal')]);
        }

        delete_transient($key);
        wp_set_password($new, $user->ID);

        // wp_set_password() ends every session; keep this one signed in and make the new cookie count for this request.
        $capture = static function ($cookie): void {
            $_COOKIE[LOGGED_IN_COOKIE] = $cookie;
        };
        add_action('set_logged_in_cookie', $capture);
        wp_set_current_user($user->ID);
        wp_set_auth_cookie($user->ID, false);
        remove_action('set_logged_in_cookie', $capture);
        wp_set_current_user($user->ID);

        Audit::log('user.password', 'wp_users', $user->ID, null, null, $user->ID);

        return rest_ensure_response(['ok' => true, 'nonce' => wp_create_nonce('wp_rest')]);
    }
}
