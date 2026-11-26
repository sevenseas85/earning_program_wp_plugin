<?php
namespace Vorwerk\Portal\Support;

final class Util
{
    public static function now(): string
    {
        return current_time('mysql');
    }

    /** Today in the site timezone. The filter exists so date rules can be tested. */
    public static function today(): string
    {
        return (string) apply_filters('vw_ep_today', current_time('Y-m-d'));
    }

    /** Strict "YYYY-MM-DD" or null. */
    public static function date(mixed $value): ?string
    {
        $value = trim((string) $value);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        return $value;
    }

    public static function add_days(string $date, int $days): string
    {
        return (new \DateTimeImmutable($date, new \DateTimeZone('UTC')))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
    }

    /** Whole days from $from to $to (negative when $to is earlier). */
    public static function days_between(string $from, string $to): int
    {
        $a = new \DateTimeImmutable($from, new \DateTimeZone('UTC'));
        $b = new \DateTimeImmutable($to, new \DateTimeZone('UTC'));
        return (int) $a->diff($b)->format('%r%a');
    }

    /** YYYY-MM-DD -> dd/mm/yyyy, for messages people read. */
    public static function human_date(string $date): string
    {
        return implode('/', array_reverse(explode('-', substr($date, 0, 10))));
    }

    /** Only REMOTE_ADDR is trusted (forwarded headers are spoofable). */
    public static function ip(): string
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
    }

    public static function portal_url(): string
    {
        $id  = (int) get_option('vw_ep_portal_page_id');
        $url = $id ? get_permalink($id) : '';
        return $url ?: home_url('/');
    }

    public static function mask_email(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');
        return substr($local, 0, 2) . str_repeat('*', max(1, strlen($local) - 2)) . '@' . $domain;
    }
}
