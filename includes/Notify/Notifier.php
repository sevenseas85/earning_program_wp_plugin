<?php
namespace Vorwerk\Portal\Notify;

use Vorwerk\Portal\Data\Repository;
use Vorwerk\Portal\Engine\RewardEngine;
use Vorwerk\Portal\Support\Util;

/**
 * Notifications for "new enrollment" and "reward earned".
 *
 * Every event becomes one row in wp_vw_notifications (the portal's notification feed) and, when
 * switched on under Vorwerk Earning -> Notifications, one email to the configured addresses.
 * {studio_email} and {advisor_email} in "Send to" add the Studio and the Advisor of that event, each with their own copy.
 * Text is rendered in the site language (Vietnamese) whoever triggers it. A mail failure is
 * recorded on the row and never undoes the enrollment or award.
 */
final class Notifier
{
    public const OPTION     = 'vw_ep_notify';
    public const ENROLLMENT = 'enrollment.new';
    public const REWARD     = 'reward.earned';
    public const EVENTS     = [self::ENROLLMENT, self::REWARD];
    /** wp-admin names of the events. */
    public const LABELS     = [self::ENROLLMENT => 'New enrollment', self::REWARD => 'Reward earned'];

    /** In "Send to": the Studio / Advisor the event is about. In the text: their email address. */
    public const STUDIO_EMAIL  = '{studio_email}';
    public const ADVISOR_EMAIL = '{advisor_email}';
    private const PEOPLE       = [self::STUDIO_EMAIL, self::ADVISOR_EMAIL];

    private const MAX_RECIPIENTS = 20;

    /** @var int[] award ids waiting for the end of the request */
    private static array $awards = [];

    // ---------------------------------------------------------------- settings

    /** Placeholder => what it means (wp-admin, English). */
    public static function placeholders(): array
    {
        $common = [
            '{campaign}'    => 'Program name',
            '{studio_name}' => 'Studio (owner) name',
            self::STUDIO_EMAIL => 'Studio (owner) email; also works in "Send to"',
            self::ADVISOR_EMAIL => 'Advisor email; also works in "Send to"',
            '{site_name}'   => 'Site name',
            '{portal_url}'  => 'Portal link',
            '{admin_url}'   => 'Link to the wp-admin screen',
        ];
        return [
            self::ENROLLMENT => [
                '{advisor_name}'    => 'Advisor name',
                '{advisor_code}'    => 'Advisor code',
                '{advisor_phone}'   => 'Advisor phone',
                '{enroll_date}'     => 'Enroll date (dd/mm/yyyy)',
                '{window_end_date}' => 'End of the sales window',
                '{welcome_package}' => 'Welcome Package status',
                '{created_by}'      => 'Who recorded the enrollment',
            ] + $common,
            self::REWARD => [
                '{recipient_name}' => 'Who earned it',
                '{recipient_code}' => 'Their code',
                '{recipient_role}' => 'Advisor / Studio Owner',
                '{reward}'         => 'Reward / gift name',
                '{rule}'           => 'Rule label',
                '{amount}'         => 'Value in VND',
                '{funded_by}'      => 'Vorwerk Vietnam / Studio Owner',
                '{earned_date}'    => 'Date earned (dd/mm/yyyy)',
            ] + $common,
        ];
    }

    /** Run something in the site language; the previous language always comes back, also after an error. */
    private static function in_site_language(callable $fn)
    {
        $switched = switch_to_locale(get_locale());
        try {
            return $fn();
        } finally {
            if ($switched) {
                restore_previous_locale();
            }
        }
    }

    /** Built-in templates, in the site language. */
    public static function defaults(): array
    {
        return self::in_site_language(static fn() => [
            self::ENROLLMENT => [
                'email'      => true,
                'recipients' => (string) get_option('admin_email'),
                'subject'    => __('New Advisor enrollment: {advisor_name}', 'vorwerk-earning-portal'),
                'body'       => __("{advisor_name} ({advisor_code}) was enrolled in {campaign} on {enroll_date} by studio {studio_name}.\nWelcome Package: {welcome_package}.\nRecorded by: {created_by}\n\n{admin_url}", 'vorwerk-earning-portal'),
            ],
            self::REWARD => [
                'email'      => true,
                'recipients' => (string) get_option('admin_email'),
                'subject'    => __('New reward earned: {reward} for {recipient_name}', 'vorwerk-earning-portal'),
                'body'       => __("{recipient_name} ({recipient_code}, {recipient_role}) of studio {studio_name} earned {reward} in {campaign} on {earned_date}.\nRule: {rule}\nValue: {amount}\nFunded by: {funded_by}\n\n{admin_url}", 'vorwerk-earning-portal'),
            ],
        ]);
    }

    /** Saved settings over the defaults. */
    public static function settings(): array
    {
        $saved = get_option(self::OPTION, []);
        $out   = self::defaults();
        foreach (self::EVENTS as $event) {
            if (isset($saved[$event]) && is_array($saved[$event])) {
                $out[$event] = array_intersect_key($saved[$event], $out[$event]) + $out[$event];
            }
        }
        return $out;
    }

    /**
     * Validate settings from the admin screen or an imported file.
     * @return array{0:array,1:string[]} [clean settings, errors]
     */
    public static function sanitize($input): array
    {
        $clean  = [];
        $errors = [];
        $input  = is_array($input) ? $input : [];
        $names  = self::LABELS;
        foreach (self::EVENTS as $event) {
            $in      = isset($input[$event]) && is_array($input[$event]) ? $input[$event] : [];
            $email   = !empty($in['email']);
            $list    = self::parse_recipients((string) ($in['recipients'] ?? ''), $bad);
            $people  = self::people((string) ($in['recipients'] ?? ''));
            $subject = trim(sanitize_text_field((string) ($in['subject'] ?? '')));
            $body    = trim(sanitize_textarea_field((string) ($in['body'] ?? '')));
            if ($bad) {
                $errors[] = $names[$event] . ': not a valid email address: ' . implode(', ', $bad) . '.';
            }
            if (count($list) > self::MAX_RECIPIENTS) {
                $errors[] = $names[$event] . ': at most ' . self::MAX_RECIPIENTS . ' recipients.';
            }
            if ($email && !$list && !$people && !$bad) {
                $errors[] = $names[$event] . ': add at least one recipient, or switch the email off.';
            }
            if ($subject === '' || $body === '') {
                $errors[] = $names[$event] . ': subject and message are required.';
            }
            $clean[$event] = [
                'email' => $email, 'recipients' => implode("\n", array_merge($people, $list)),
                'subject' => mb_substr($subject, 0, 200), 'body' => mb_substr($body, 0, 5000),
            ];
        }
        return [$clean, $errors];
    }

    /** The people placeholders used in a "Send to" text. @return string[] */
    public static function people(string $recipients): array
    {
        return array_values(array_filter(self::PEOPLE, static fn($p) => stripos($recipients, $p) !== false));
    }

    /** An active member's address, else ''. */
    private static function member_email(array $profile): string
    {
        $email = (string) ($profile['email'] ?? '');
        return ($profile['status'] ?? '') === 'active' && is_email($email) ? $email : '';
    }

    /** "a@x.vn, b@y.vn" or one per line -> unique valid fixed addresses; invalid ones go to $bad. People placeholders are left out. */
    public static function parse_recipients(string $raw, ?array &$bad = null): array
    {
        $bad  = [];
        $list = [];
        $raw  = str_ireplace(self::PEOPLE, ' ', $raw);
        foreach (preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $item) {
            $email = sanitize_email($item);
            if ($email !== '' && is_email($email)) {
                $list[strtolower($email)] = $email;
            } else {
                $bad[] = sanitize_text_field($item);
            }
        }
        return array_values($list);
    }

    // ------------------------------------------------------------------ events

    /** Call after the enrollment transaction has committed. */
    public static function enrollment(int $enrollmentId): void
    {
        try {
            self::in_site_language(static fn() => self::announce_enrollment($enrollmentId));
        } catch (\Throwable $ex) {
            error_log('Vorwerk Earning Portal: enrollment notification failed: ' . $ex->getMessage());
        }
    }

    private static function announce_enrollment(int $enrollmentId): void
    {
        $e = Repository::enrollment($enrollmentId);
        if (!$e) {
            return;
        }
        $advisor  = Repository::profile($e['advisor_id']) ?: [];
        $studio   = Repository::profile($e['studio_id']) ?: [];
        $campaign = Repository::campaign($e['campaign_id']) ?: [];
        $welcome  = RewardEngine::welcome_status($e, Repository::rules($e['campaign_id'], false));
        $vars     = [
            '{advisor_name}'    => (string) ($advisor['full_name'] ?? ''),
            '{advisor_code}'    => (string) ($advisor['advisor_code'] ?? ''),
            '{advisor_email}'   => (string) ($advisor['email'] ?? ''),
            '{advisor_phone}'   => (string) ($advisor['phone'] ?? ''),
            '{enroll_date}'     => Util::human_date($e['enroll_date']),
            '{window_end_date}' => Util::human_date((string) $e['window_end_date']),
            '{welcome_package}' => $welcome === 'not_eligible' ? __('Not eligible', 'vorwerk-earning-portal')
                : ($welcome === 'sent' ? __('Sent', 'vorwerk-earning-portal') : __('Pending', 'vorwerk-earning-portal')),
            '{created_by}'      => wp_get_current_user()->display_name ?: '—',
            '{admin_url}'       => admin_url('admin.php?page=vw-enrollments'),
        ] + self::common($campaign, $studio);
        $feed = [
            'title' => sprintf(__('New enrollment: %s', 'vorwerk-earning-portal'), $vars['{advisor_name}']),
            'body'  => sprintf(__('%1$s was enrolled in %2$s on %3$s by studio %4$s.', 'vorwerk-earning-portal'),
                $vars['{advisor_name}'], $vars['{campaign}'], $vars['{enroll_date}'], $vars['{studio_name}']),
        ];
        self::dispatch(self::ENROLLMENT, $e['id'], $vars, $feed, [self::STUDIO_EMAIL => $studio, self::ADVISOR_EMAIL => $advisor], [
            'campaign_id' => $e['campaign_id'], 'studio_id' => $e['studio_id'], 'profile_id' => $e['advisor_id'],
        ]);
    }

    /**
     * A new award was written. Sent at the end of the request, so an award that a rolled-back
     * transaction or a later sync removed again is never announced.
     */
    public static function award_earned(int $awardId): void
    {
        if (!self::$awards) {
            add_action('shutdown', [self::class, 'flush'], 5);
        }
        self::$awards[$awardId] = $awardId;
    }

    public static function flush(): void
    {
        $ids          = self::$awards;
        self::$awards = [];
        foreach ($ids as $id) {
            try {
                self::in_site_language(static fn() => self::announce_reward($id));
            } catch (\Throwable $ex) {
                error_log('Vorwerk Earning Portal: reward notification failed: ' . $ex->getMessage());
            }
        }
    }

    private static function announce_reward(int $awardId): void
    {
        $a = Repository::award($awardId);
        if (!$a || $a['status'] !== 'earned') {
            return;
        }
        $recipient = Repository::profile($a['recipient_profile_id']) ?: [];
        $studio    = Repository::profile($a['studio_id']) ?: [];
        $advisor   = ($recipient['role_type'] ?? '') === 'vw_advisor' ? $recipient : []; // a Studio Owner's own reward has no Advisor
        $rule      = Repository::rule($a['rule_id']) ?: [];
        $campaign  = Repository::campaign($a['campaign_id']) ?: [];
        $reward    = (string) ($a['reward_item_name'] ?: ($rule['rule_label'] ?? ''));
        $vars      = [
            '{recipient_name}' => (string) ($recipient['full_name'] ?? ''),
            '{advisor_email}'  => (string) ($advisor['email'] ?? ''),
            '{recipient_code}' => (string) ($recipient['advisor_code'] ?? ''),
            '{recipient_role}' => ($recipient['role_type'] ?? '') === 'vw_studio_owner'
                ? __('Studio Owner', 'vorwerk-earning-portal') : __('Advisor', 'vorwerk-earning-portal'),
            '{reward}'         => $reward,
            '{rule}'           => (string) ($rule['rule_label'] ?? ''),
            '{amount}'         => $a['amount_vnd'] === null ? '—' : number_format((float) $a['amount_vnd'], 0, ',', '.') . ' VND',
            '{funded_by}'      => $a['funded_by'] === 'vvn' ? 'Vorwerk Vietnam' : __('Studio Owner', 'vorwerk-earning-portal'),
            '{earned_date}'    => Util::human_date($a['earned_at']),
            '{admin_url}'      => admin_url('admin.php?page=vw-rewards'),
        ] + self::common($campaign, $studio);
        $feed = [
            'title' => sprintf(__('Reward earned: %s', 'vorwerk-earning-portal'), $reward),
            'body'  => sprintf(__('%1$s earned %2$s in %3$s on %4$s.', 'vorwerk-earning-portal'),
                $vars['{recipient_name}'], $reward, $vars['{campaign}'], $vars['{earned_date}']),
        ];
        self::dispatch(self::REWARD, $a['id'], $vars, $feed, [self::STUDIO_EMAIL => $studio, self::ADVISOR_EMAIL => $advisor], [
            'campaign_id' => $a['campaign_id'], 'studio_id' => $a['studio_id'], 'profile_id' => $a['recipient_profile_id'],
        ]);
    }

    private static function common(array $campaign, array $studio): array
    {
        return [
            '{campaign}'    => (string) ($campaign['campaign_name'] ?? ''),
            '{studio_name}' => (string) ($studio['full_name'] ?? ''),
            self::STUDIO_EMAIL => (string) ($studio['email'] ?? ''),
            '{site_name}'   => wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES),
            '{portal_url}'  => Util::portal_url(),
        ];
    }

    /** One feed row per event and record (the unique key stops repeats), then the email(s). */
    private static function dispatch(string $event, int $recordId, array $vars, array $feed, array $members, array $scope): void
    {
        global $wpdb;
        $cfg  = self::settings()[$event];
        $to   = $cfg['email'] ? self::parse_recipients($cfg['recipients']) : [];
        // The Studio and the Advisor each get their own copy, so nobody sees the other addresses.
        $mails = $to ? [$to] : [];
        $seen  = array_map('strtolower', $to);
        foreach ($cfg['email'] ? self::people($cfg['recipients']) : [] as $who) {
            $own = self::member_email($members[$who]);
            if ($own !== '' && !in_array(strtolower($own), $seen, true)) {
                $mails[] = [$own];
                $seen[]  = strtolower($own);
            }
        }
        $all  = array_merge([], ...$mails);
        $rows = $wpdb->query($wpdb->prepare(
            'INSERT IGNORE INTO ' . Repository::t('notifications') . ' (event, campaign_id, studio_id, profile_id, record_id, title, body, email_status, email_to, created_at)
             VALUES (%s, %d, %d, %d, %d, %s, %s, %s, %s, %s)',
            $event, $scope['campaign_id'], $scope['studio_id'], $scope['profile_id'], $recordId,
            mb_substr($feed['title'], 0, 255), $feed['body'], 'off', $all ? implode(', ', $all) : null, Util::now()
        ));
        if (!$rows) {
            return; // already announced (or the table is missing): never send twice
        }
        $id = (int) $wpdb->insert_id;
        if (!$mails) {
            return;
        }
        $subject = str_replace(["\r", "\n"], ' ', strtr($cfg['subject'], $vars));
        $body    = strtr($cfg['body'], $vars);
        $sent    = true;
        foreach ($mails as $list) {
            try {
                $sent = wp_mail($list, $subject, $body) && $sent;
            } catch (\Throwable $ex) {
                $sent = false;
                error_log('Vorwerk Earning Portal: wp_mail failed: ' . $ex->getMessage());
            }
        }
        Repository::update('notifications', ['email_status' => $sent ? 'sent' : 'failed'], ['id' => $id]);
    }

    /** "Send test email" on the settings screen: sample values, nothing is recorded. */
    public static function test(string $event, array $cfg, array $to): bool
    {
        $sample = [];
        foreach (array_keys(self::placeholders()[$event]) as $key) {
            $sample[$key] = '[' . trim($key, '{}') . ']';
        }
        $sample = array_merge($sample, [
            '{site_name}' => wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES),
            '{portal_url}' => Util::portal_url(), '{admin_url}' => admin_url('admin.php?page=vw-notifications'),
        ]);
        $subject = '[TEST] ' . str_replace(["\r", "\n"], ' ', strtr($cfg['subject'], $sample));
        return (bool) self::in_site_language(static fn() => wp_mail($to, $subject, strtr($cfg['body'], $sample)));
    }
}
