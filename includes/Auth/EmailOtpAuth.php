<?php
namespace Vorwerk\Portal\Auth;

use Vorwerk\Portal\Data\Audit;
use Vorwerk\Portal\Data\Repository;
use Vorwerk\Portal\Roles;
use Vorwerk\Portal\Support\Util;

/**
 * Two-step login: password check -> 6-digit emailed OTP -> WordPress session.
 * OTPs live in transients (hashed), 10 min TTL, 60 s resend cooldown, max 5 verify attempts and 5 resends.
 * Wrong codes are also counted per account, so signing in again does not buy more guesses.
 */
final class EmailOtpAuth
{
    public const TTL          = 600;
    public const RESEND_AFTER = 60;
    public const MAX_ATTEMPTS = 5;
    public const MAX_RESENDS  = 5;

    private const LOGIN_MAX_FAILS = 5;     // per identifier+IP
    private const LOGIN_MAX_IP    = 20;    // per IP
    private const CODE_MAX_FAILS  = 10;    // wrong codes per account, over all its sign-ins
    private const LOGIN_WINDOW    = 900;   // 15 min

    private static bool $internal = false;

    public static function hooks(): void
    {
        // Portal users must not bypass the OTP step through wp-login.php / XML-RPC / app passwords.
        add_filter('authenticate', [self::class, 'block_direct_login'], 100);
    }

    public static function block_direct_login($user)
    {
        if (self::$internal || !($user instanceof \WP_User)) {
            return $user;
        }
        if (array_intersect(Roles::PORTAL_ROLES, (array) $user->roles)) {
            return new \WP_Error('vw_use_portal', __('Please sign in through the Earning Portal.', 'vorwerk-earning-portal'));
        }
        return $user;
    }

    /**
     * The role an account has in the portal, or null when it may not use it.
     * Admins (vw_manage) need no profile, but an inactive profile still blocks them.
     */
    public static function portal_role(\WP_User $user): ?string
    {
        $profile = Repository::profile_by_user($user->ID);
        if ($profile && $profile['status'] !== 'active') {
            return null;
        }
        if (user_can($user, 'vw_manage')) {
            return 'vw_admin';
        }
        if (user_can($user, 'vw_view_all')) {
            return 'vw_sale_admin'; // read-only, every studio
        }
        $ok = $profile
            && in_array($profile['role_type'], ['vw_studio_owner', 'vw_advisor'], true)
            && array_intersect(Roles::PORTAL_ROLES, (array) $user->roles);
        return $ok ? $profile['role_type'] : null;
    }

    // ---------------------------------------------------------------- step 1

    /** @return array|\WP_Error */
    public static function start(string $identifier, string $password)
    {
        $identifier = trim($identifier);
        $ip         = Util::ip();
        $idKey      = 'vw_rl_' . md5($ip . '|' . strtolower($identifier));
        $ipKey      = 'vw_rlip_' . md5($ip);

        if ($identifier === '' || $password === '') {
            return new \WP_Error('vw_invalid', __('Enter your email/username and password.', 'vorwerk-earning-portal'), ['status' => 400]);
        }
        if ((int) get_transient($idKey) >= self::LOGIN_MAX_FAILS || (int) get_transient($ipKey) >= self::LOGIN_MAX_IP) {
            return self::rate_limited();
        }

        self::$internal = true;
        $user           = wp_authenticate($identifier, $password);
        self::$internal = false;

        $ok = $user instanceof \WP_User && self::portal_role($user) !== null;

        if (!$ok) {
            self::bump($idKey);
            self::bump($ipKey);
            // One generic message for every failure: no account / status enumeration.
            return new \WP_Error('vw_invalid', __('Invalid credentials or inactive account.', 'vorwerk-earning-portal'), ['status' => 401]);
        }

        delete_transient($idKey);
        if (self::codes_blocked($user->ID)) {
            return self::rate_limited();
        }

        $token = bin2hex(random_bytes(32));
        $otp   = self::new_code();
        self::store($token, [
            'user_id'    => $user->ID,
            'hash'       => wp_hash($otp),
            'attempts'   => 0,
            'resends'    => 0,
            'expires'    => time() + self::TTL,
            'resend_at'  => time() + self::RESEND_AFTER,
        ]);

        if (!self::send_mail($user, $otp)) {
            delete_transient(self::key($token));
            return new \WP_Error('vw_mail_failed', __('We could not send the verification email. Please contact your administrator.', 'vorwerk-earning-portal'), ['status' => 500]);
        }

        return [
            'challenge_token' => $token,
            'email_hint'      => Util::mask_email($user->user_email),
            'expires_in'      => self::TTL,
            'resend_in'       => self::RESEND_AFTER,
        ];
    }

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
        $user = get_userdata($data['user_id']);
        if (!$user) {
            return new \WP_Error('vw_invalid', __('Verification expired. Please sign in again.', 'vorwerk-earning-portal'), ['status' => 401]);
        }
        if (self::codes_blocked($user->ID)) {
            return self::rate_limited();
        }
        if (($data['resends'] ?? 0) >= self::MAX_RESENDS) {
            return new \WP_Error('vw_resend_limit', __('Too many codes requested. Please sign in again.', 'vorwerk-earning-portal'), ['status' => 429]);
        }
        $otp = self::new_code();
        $data['resends']   = ($data['resends'] ?? 0) + 1;
        $data['hash']      = wp_hash($otp);
        $data['attempts']  = 0;
        $data['expires']   = time() + self::TTL;
        $data['resend_at'] = time() + self::RESEND_AFTER;
        self::store($token, $data);

        if (!self::send_mail($user, $otp)) {
            return new \WP_Error('vw_mail_failed', __('We could not send the verification email.', 'vorwerk-earning-portal'), ['status' => 500]);
        }
        return ['expires_in' => self::TTL, 'resend_in' => self::RESEND_AFTER];
    }

    // ---------------------------------------------------------------- step 2

    /** @return array|\WP_Error */
    public static function verify(string $token, string $code)
    {
        $data = self::load($token);
        if (is_wp_error($data)) {
            return $data;
        }
        if ($data['attempts'] >= self::MAX_ATTEMPTS) {
            delete_transient(self::key($token));
            return new \WP_Error('vw_locked', __('Too many incorrect codes. Please sign in again.', 'vorwerk-earning-portal'), ['status' => 429]);
        }

        if (self::codes_blocked($data['user_id'])) {
            delete_transient(self::key($token));
            return self::rate_limited();
        }

        $code = preg_replace('/\D/', '', $code);
        if (!hash_equals($data['hash'], wp_hash($code))) {
            self::bump(self::fails_key($data['user_id']));
            $data['attempts']++;
            if ($data['attempts'] >= self::MAX_ATTEMPTS) {
                delete_transient(self::key($token));
                return new \WP_Error('vw_locked', __('Too many incorrect codes. Please sign in again.', 'vorwerk-earning-portal'), ['status' => 429]);
            }
            self::store($token, $data);
            $left = self::MAX_ATTEMPTS - $data['attempts'];
            return new \WP_Error('vw_bad_code', sprintf(__('Incorrect code. %d attempt(s) left.', 'vorwerk-earning-portal'), $left), ['status' => 401]);
        }

        delete_transient(self::key($token)); // single use
        delete_transient(self::fails_key($data['user_id']));

        $user    = get_userdata($data['user_id']);
        $role    = $user ? self::portal_role($user) : null;
        if (!$user || $role === null) {
            return new \WP_Error('vw_invalid', __('Invalid credentials or inactive account.', 'vorwerk-earning-portal'), ['status' => 401]);
        }

        self::start_session($user);
        do_action('wp_login', $user->user_login, $user);

        Audit::log('login', 'wp_users', $user->ID, null, ['role' => $role], $user->ID);

        return [
            'nonce'    => wp_create_nonce('wp_rest'),
            'redirect' => Util::portal_url(),
            'role'     => $role,
        ];
    }

    /** Sign the user in and make the new cookie count for this request, so a REST nonce made now fits the new session. */
    public static function start_session(\WP_User $user): void
    {
        $capture = static function ($cookie): void {
            $_COOKIE[LOGGED_IN_COOKIE] = $cookie;
        };
        add_action('set_logged_in_cookie', $capture);
        wp_set_current_user($user->ID);
        wp_set_auth_cookie($user->ID, false);
        remove_action('set_logged_in_cookie', $capture);
        wp_set_current_user($user->ID);
    }

    // --------------------------------------------------------------- helpers

    public static function new_code(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    private static function key(string $token): string
    {
        return 'vw_otp_' . hash('sha256', $token);
    }

    private static function fails_key(int $userId): string
    {
        return 'vw_otpf_' . $userId;
    }

    /** True after too many wrong codes for this account in the last 15 minutes. */
    private static function codes_blocked(int $userId): bool
    {
        return (int) get_transient(self::fails_key($userId)) >= self::CODE_MAX_FAILS;
    }

    public static function rate_limited(): \WP_Error
    {
        return new \WP_Error('vw_rate_limited', __('Too many attempts. Please try again in 15 minutes.', 'vorwerk-earning-portal'), ['status' => 429]);
    }

    private static function store(string $token, array $data): void
    {
        $ttl = max(1, $data['expires'] - time());
        set_transient(self::key($token), $data, $ttl);
    }

    /** @return array|\WP_Error */
    private static function load(string $token)
    {
        $data = preg_match('/^[a-f0-9]{64}$/', $token) ? get_transient(self::key($token)) : false;
        if (!is_array($data) || $data['expires'] < time()) {
            return new \WP_Error('vw_expired', __('Verification expired. Please sign in again.', 'vorwerk-earning-portal'), ['status' => 401]);
        }
        return $data;
    }

    public static function bump(string $key, int $window = self::LOGIN_WINDOW): void
    {
        set_transient($key, (int) get_transient($key) + 1, $window);
    }

    private static function send_mail(\WP_User $user, string $otp): bool
    {
        $site    = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        $minutes = (int) (self::TTL / 60);
        $subject = sprintf(__('[%1$s] Your verification code: %2$s', 'vorwerk-earning-portal'), $site, $otp);
        $body    = sprintf(
            __("Your Earning Portal verification code is:\n\n    %1\$s\n\nIt expires in %2\$d minutes. If you did not try to sign in, please ignore this email and tell your administrator.", 'vorwerk-earning-portal'),
            $otp,
            $minutes
        );
        return (bool) wp_mail($user->user_email, $subject, $body);
    }
}
