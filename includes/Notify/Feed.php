<?php
namespace Vorwerk\Portal\Notify;

use Vorwerk\Portal\Data\Repository;
use Vorwerk\Portal\Support\Util;

/**
 * Reads the notification feed for one viewer. A scope is [sql, args]:
 * staff see everything, a Studio Owner their studio, an Advisor their own items.
 */
final class Feed
{
    public static function scope(bool $all, ?array $profile): ?array
    {
        if ($all) {
            return ['1=1', []];
        }
        if (!$profile) {
            return null;
        }
        if ($profile['role_type'] === 'vw_studio_owner') {
            return ['(n.studio_id = %d OR n.profile_id = %d)', [$profile['id'], $profile['id']]];
        }
        return ['n.profile_id = %d', [$profile['id']]];
    }

    private static function from(array $scope, int $userId): array
    {
        $sql = 'FROM ' . Repository::t('notifications') . ' n
                LEFT JOIN ' . Repository::t('notification_reads') . " r ON r.notification_id = n.id AND r.user_id = %d
                WHERE {$scope[0]}";
        return [$sql, array_merge([$userId], $scope[1])];
    }

    /** @return array{items:array,total:int,unread:int} */
    public static function page(array $scope, int $userId, int $page, int $perPage): array
    {
        global $wpdb;
        [$from, $args] = self::from($scope, $userId);
        $total  = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) {$from}", ...$args));
        $unread = self::unread($scope, $userId);
        $items  = $wpdb->get_results($wpdb->prepare(
            "SELECT n.*, r.read_at {$from} ORDER BY n.id DESC LIMIT %d OFFSET %d",
            ...array_merge($args, [$perPage, max(0, ($page - 1) * $perPage)])
        ), ARRAY_A) ?: [];
        return ['items' => $items, 'total' => $total, 'unread' => $unread];
    }

    public static function unread(array $scope, int $userId): int
    {
        global $wpdb;
        [$from, $args] = self::from($scope, $userId);
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) {$from} AND r.user_id IS NULL", ...$args));
    }

    /** Mark the given ids (or, with null, everything in scope) as read by this user. */
    public static function mark_read(array $scope, int $userId, ?array $ids): void
    {
        global $wpdb;
        $where = $scope[0];
        $args  = array_merge([$userId, Util::now()], $scope[1]);
        if ($ids !== null) {
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
            if (!$ids) {
                return;
            }
            $where .= ' AND n.id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')';
            $args   = array_merge($args, $ids);
        }
        $wpdb->query($wpdb->prepare(
            'INSERT IGNORE INTO ' . Repository::t('notification_reads') . ' (user_id, notification_id, read_at)
             SELECT %d, n.id, %s FROM ' . Repository::t('notifications') . " n WHERE {$where}",
            ...$args
        ));
    }
}
