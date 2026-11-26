<?php
namespace Vorwerk\Portal\Data;

use Vorwerk\Portal\Support\Util;

final class Audit
{
    public static function log(string $action, string $table, int $recordId, mixed $old = null, mixed $new = null, ?int $userId = null, ?string $reason = null): void
    {
        global $wpdb;
        $wpdb->insert(Repository::t('audit_logs'), [
            'user_id'      => $userId ?? get_current_user_id(),
            'action_type'  => substr($action, 0, 60),
            'target_table' => substr($table, 0, 60),
            'record_id'    => $recordId,
            'old_value'    => $old === null ? null : wp_json_encode($old),
            'new_value'    => $new === null ? null : wp_json_encode($new),
            'reason'       => $reason === null || $reason === '' ? null : mb_substr($reason, 0, 255),
            'ip_address'   => Util::ip(),
            'created_at'   => Util::now(),
        ]);
    }

    /** @return array{items:array,total:int} */
    public static function search(string $search, int $page, int $perPage): array
    {
        global $wpdb;
        $t     = Repository::t('audit_logs');
        $where = '1=1';
        $args  = [];
        if ($search !== '') {
            $like  = '%' . $wpdb->esc_like($search) . '%';
            $where = '(a.action_type LIKE %s OR a.target_table LIKE %s OR a.old_value LIKE %s OR a.new_value LIKE %s OR a.reason LIKE %s OR u.display_name LIKE %s OR a.ip_address LIKE %s)';
            $args  = array_fill(0, 7, $like);
        }
        $from  = "FROM {$t} a LEFT JOIN {$wpdb->users} u ON u.ID = a.user_id WHERE {$where}";
        $count = "SELECT COUNT(*) {$from}";
        $total = (int) $wpdb->get_var($args ? $wpdb->prepare($count, ...$args) : $count);
        $sql   = "SELECT a.*, u.display_name {$from} ORDER BY a.id DESC LIMIT %d OFFSET %d";
        $items = $wpdb->get_results($wpdb->prepare($sql, ...[...$args, $perPage, max(0, ($page - 1) * $perPage)]), ARRAY_A) ?: [];
        return ['items' => $items, 'total' => $total];
    }
}
