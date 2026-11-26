<?php
namespace Vorwerk\Portal\Api;

use Vorwerk\Portal\Auth\EmailOtpAuth;

final class AuthController extends BaseController
{
    public function register(): void
    {
        // Public by design: these establish identity. Brute force is limited inside EmailOtpAuth.
        $this->route('/auth/login', 'POST', [$this, 'login'], '__return_true');
        $this->route('/auth/verify-otp', 'POST', [$this, 'verify'], '__return_true');
        $this->route('/auth/resend-otp', 'POST', [$this, 'resend'], '__return_true');
        $this->route('/auth/logout', 'POST', [$this, 'logout'], 'is_user_logged_in');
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
}
