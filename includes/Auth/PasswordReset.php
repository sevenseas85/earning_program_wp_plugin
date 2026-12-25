<?php
namespace Vorwerk\Portal\Auth;

use Vorwerk\Portal\Data\Audit;
use Vorwerk\Portal\Support\Util;

/**
 * "Forgot password": identifier -> 6-digit emailed code -> new password -> WordPress session.
 * Every reply is the same whether or not the account exists: unknown and inactive accounts get a decoy
 * challenge that behaves like a real one but sends no email and never accepts a code.
 * The code is the only secret here (no password was checked), so wrong codes are capped per day as well.
 */
final class PasswordReset
{
    private const REQUESTS_PER_IP  = 20;    // per 15 min
    private const FAILS_PER_IP     = 20;    // wrong codes, per 15 min
    private const SENDS_PER_USER   = 5;     // emails, per 15 min
    private const FAILS_PER_USER   = 10;    // wrong codes, per 15 min
    private const FAILS_PER_DAY    = 20;    // wrong codes per account, per 24 h
    private const WINDOW           = 900;

    // ---------------------------------------------------------------- step 1

    /** @return array|\WP_Error */
    public static function request(string $identifier)
    {
        $identifier = trim($identifier);
        if ($identifier === '') {
            return new \WP_Error('vw_invalid', __('Enter your email or username.', 'vorwerk-earning-portal'), ['status' => 400]);
        }
        $ipKey = 'vw_rstip_' . md5(Util::ip());
        if ((int) get_transient($ipKey) >= self::REQUESTS_PER_IP) {
            return EmailOtpAuth::rate_limited();
        }
        EmailOtpAuth::bump($ipKey, self::WINDOW);

        $user    = self::find_user($identifier);
        $subject = $user ? 'u' . $user->ID : md5(strtolower($identifier));
        if (self::blocked($subject)) {
            return EmailOtpAuth::rate_limited();
        }

        $token = bin2hex(random_bytes(32));
        self::issue($token, ['user_id' => $user ? $user->ID : 0, 'subject' => $subject, 'resends' => 0]);

        return [
            'challenge_token' => $token,
            'expires_in'      => EmailOtpAuth::TTL,
            'resend_in'       => EmailOtpAuth::RESEND_AFTER,
        ];
    }

    /** @return array|\WP_Error */
    public static function resend(string $token)
    {
        $data = self::load($token);
        if (is_wp_error($data)) {
            return $data;
        }
        $wait = $data['resend_at'] - time();
        if ($wait > 0) {
            return new \WP_Error('vw_cooldown', sprintf(__('Please wait %ds before requesting a new code.', 'vorwerk-earning-portal'), $wait), ['status' => 429, 'retry_after' => $wait]);
        }
        if (self::blocked($data['subject'])) {
            return EmailOtpAuth::rate_limited();
        }
        if ($data['resends'] >= EmailOtpAuth::MAX_RESENDS) {
            return self::start_again();
        }
        $data['resends']++;
        self::issue($token, $data);
        return ['expires_in' => EmailOtpAuth::TTL, 'resend_in' => EmailOtpAuth::RESEND_AFTER];
    }

    // ---------------------------------------------------------------- step 2

    /** @return array|\WP_Error */
    public static function confirm(string $token, string $code, string $new, string $confirm)
    {
        // Checked first, so a password that is refused does not use up a try.
        if (strlen(trim($new)) < 8) {
            return new \WP_Error('vw_invalid', __('The new password must be at least 8 characters.', 'vorwerk-earning-portal'), ['status' => 422]);
        }
        if ($new !== $confirm) {
            return new \WP_Error('vw_invalid', __('The new passwords do not match.', 'vorwerk-earning-portal'), ['status' => 422]);
        }

        // One try at a time per challenge, so parallel requests cannot get past the counters.
        global $wpdb;
        $lock = 'vw_rst_' . substr(hash('sha256', $token), 0, 40);
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== '1') {
            return EmailOtpAuth::rate_limited();
        }
        try {
            $user = self::check_code($token, $code);
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
        if (is_wp_error($user)) {
            return $user;
        }

        wp_set_password($new, $user->ID);
        \WP_Session_Tokens::get_instance($user->ID)->destroy_all();
        $user = get_userdata($user->ID);
        $role = EmailOtpAuth::portal_role($user);

        EmailOtpAuth::start_session($user);
        do_action('wp_login', $user->user_login, $user);
        Audit::log('user.password_reset', 'wp_users', $user->ID, null, ['role' => $role], $user->ID);

        $site = self::site_name();
        self::mail_later(
            $user->user_email,
            sprintf(__('[%s] Your password was changed', 'vorwerk-earning-portal'), $site),
            __("The password of your Earning Portal account was just changed.\n\nIf this was not you, please contact your administrator immediately.", 'vorwerk-earning-portal')
        );

        return ['nonce' => wp_create_nonce('wp_rest'), 'redirect' => Util::portal_url(), 'role' => $role];
    }

    /** Uses up one try. Returns the account when the code is right. @return \WP_User|\WP_Error */
    private static function check_code(string $token, string $code)
    {
        $data = self::load($token);
        if (is_wp_error($data)) {
            return $data;
        }
        $ipKey = 'vw_rstfip_' . md5(Util::ip());
        if (self::blocked($data['subject']) || (int) get_transient($ipKey) >= self::FAILS_PER_IP) {
            return EmailOtpAuth::rate_limited();
        }

        $code = preg_replace('/\D/', '', $code);
        $user = $data['user_id'] ? get_userdata($data['user_id']) : false;
        if (!hash_equals($data['hash'], self::hash($code)) || !$user) {
            EmailOtpAuth::bump($ipKey, self::WINDOW);
            EmailOtpAuth::bump('vw_rstf_' . $data['subject'], self::WINDOW);
            EmailOtpAuth::bump('vw_rstd_' . $data['subject'], DAY_IN_SECONDS);
            $data['attempts']++;
            $left = EmailOtpAuth::MAX_ATTEMPTS - $data['attempts'];
            if ($left <= 0) {
                delete_transient(self::key($token));
                return self::start_again();
            }
            self::store($token, $data);
            return new \WP_Error('vw_bad_code', sprintf(__('Incorrect code. %d attempt(s) left.', 'vorwerk-earning-portal'), $left), ['status' => 401]);
        }

        delete_transient(self::key($token)); // single use
        if (EmailOtpAuth::portal_role($user) === null) { // deactivated after the code was sent
            return self::start_again();
        }
        delete_transient('vw_rstf_' . $data['subject']);
        delete_transient('vw_rstd_' . $data['subject']);
        return $user;
    }

    // --------------------------------------------------------------- helpers

    /** The account, only when it may use the portal and may reset its password. */
    private static function find_user(string $identifier): ?\WP_User
    {
        $user = get_user_by('login', $identifier);
        if (!$user && is_email($identifier)) {
            $user = get_user_by('email', $identifier);
        }
        if (!$user || EmailOtpAuth::portal_role($user) === null) {
            return null;
        }
        return apply_filters('allow_password_reset', true, $user->ID) === true ? $user : null;
    }

    /** New code for this challenge; emailed only for a real account that is under its sending limit. */
    private static function issue(string $token, array $data): void
    {
        $code = EmailOtpAuth::new_code();
        $user = $data['user_id'] ? get_userdata($data['user_id']) : false;
        self::store($token, [
            'hash'      => self::hash($code),
            'attempts'  => 0,
            'expires'   => time() + EmailOtpAuth::TTL,
            'resend_at' => time() + EmailOtpAuth::RESEND_AFTER,
        ] + $data);

        $sendKey = 'vw_rsts_' . $data['subject'];
        if (!$user || (int) get_transient($sendKey) >= self::SENDS_PER_USER) {
            return;
        }
        EmailOtpAuth::bump($sendKey, self::WINDOW);
        self::mail_later(
            $user->user_email,
            sprintf(__('[%1$s] Your password reset code: %2$s', 'vorwerk-earning-portal'), self::site_name(), $code),
            sprintf(
                __("Your code to reset your Earning Portal password is:\n\n    %1\$s\n\nIt expires in %2\$d minutes. If you did not ask to reset your password, please ignore this email. Your password stays the same.", 'vorwerk-earning-portal'),
                $code,
                (int) (EmailOtpAuth::TTL / 60)
            )
        );
    }

    /** Sent after the reply where the server allows it, so the reply time does not tell whether an account exists. */
    private static function mail_later(string $to, string $subject, string $body): void
    {
        add_action('shutdown', static function () use ($to, $subject, $body): void {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                litespeed_finish_request();
            }
            if (!wp_mail($to, $subject, $body)) {
                error_log('Vorwerk Earning Portal: a password reset email could not be sent.');
            }
        });
    }

    private static function site_name(): string
    {
        return wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
    }

    private static function blocked(string $subject): bool
    {
        return (int) get_transient('vw_rstf_' . $subject) >= self::FAILS_PER_USER
            || (int) get_transient('vw_rstd_' . $subject) >= self::FAILS_PER_DAY;
    }

    private static function hash(string $code): string
    {
        return wp_hash('reset|' . $code);
    }

    /** Own prefix: a sign-in challenge is never valid here, or the reverse. */
    private static function key(string $token): string
    {
        return 'vw_rst_' . hash('sha256', $token);
    }

    private static function store(string $token, array $data): void
    {
        set_transient(self::key($token), $data, max(1, $data['expires'] - time()));
    }

    /** @return array|\WP_Error */
    private static function load(string $token)
    {
        $data = preg_match('/^[a-f0-9]{64}$/', $token) ? get_transient(self::key($token)) : false;
        return is_array($data) && $data['expires'] >= time() ? $data : self::start_again();
    }

    private static function start_again(): \WP_Error
    {
        return new \WP_Error('vw_expired', __('This code can no longer be used. Please go back and request a new one.', 'vorwerk-earning-portal'), ['status' => 401]);
    }
}
