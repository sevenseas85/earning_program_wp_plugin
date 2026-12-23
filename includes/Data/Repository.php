<?php
namespace Vorwerk\Portal\Data;

use Vorwerk\Portal\Database\Schema;

/** Thin data-access layer over the custom wp_vw_* tables. All values are prepared. */
final class Repository
{
    private const INTS = [
        'id', 'wp_user_id', 'parent_studio_id', 'campaign_id', 'advisor_id', 'studio_id', 'enrollment_id', 'rule_id',
        'recipient_profile_id', 'sale_id', 'orientation_completed', 'submitted_by', 'created_by', 'updated_by', 'uploaded_by',
        'file_size', 'qualifier_min_units', 'min_units', 'max_units', 'window_days', 'max_awards_per_recipient',
        'priority_order', 'is_active', 'welcome_excluded', 'enroll_period_strict', 'window_cap_at_end', 'enroll_backdate_days',
    ];

    public static function t(string $name): string
    {
        return Schema::table($name);
    }

    private static function cast(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }
        foreach (self::INTS as $k) {
            if (isset($row[$k])) {
                $row[$k] = (int) $row[$k];
            }
        }
        return $row;
    }

    private static function row(string $sql, array $args = []): ?array
    {
        global $wpdb;
        return self::cast($wpdb->get_row($args ? $wpdb->prepare($sql, ...$args) : $sql, ARRAY_A));
    }

    private static function rows(string $sql, array $args = []): array
    {
        global $wpdb;
        return array_map([self::class, 'cast'], $wpdb->get_results($args ? $wpdb->prepare($sql, ...$args) : $sql, ARRAY_A) ?: []);
    }

    /** Build "WHERE" from column => value pairs; null or '' values are ignored. */
    private static function where(array $filters): array
    {
        $where = ['1=1'];
        $args  = [];
        foreach ($filters as $column => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $where[] = $column . (is_int($value) ? ' = %d' : ' = %s');
            $args[]  = $value;
        }
        return [implode(' AND ', $where), $args];
    }

    /** Rows of a table whose $column is one of $ids: one query for a whole list instead of one per row. */
    private static function rows_in(string $table, string $column, array $ids, string $order = 'id'): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '%d'));
        return self::rows('SELECT * FROM ' . self::t($table) . " WHERE {$column} IN ({$in}) ORDER BY {$order}", $ids);
    }

    /** @return array<int, array[]> rows grouped by one of their columns */
    private static function group(array $rows, string $column): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[$row[$column]][] = $row;
        }
        return $out;
    }

    /** Returns the new id, or 0 when the insert failed (for example a unique key collision). */
    public static function insert(string $table, array $data): int
    {
        global $wpdb;
        $suppress = $wpdb->suppress_errors(true);
        $ok       = $wpdb->insert(self::t($table), $data);
        $wpdb->suppress_errors($suppress);
        return $ok ? (int) $wpdb->insert_id : 0;
    }

    public static function update(string $table, array $data, array $where): bool
    {
        global $wpdb;
        $suppress = $wpdb->suppress_errors(true);
        $ok       = $wpdb->update(self::t($table), $data, $where);
        $wpdb->suppress_errors($suppress);
        return $ok !== false;
    }

    public static function delete(string $table, array $where): void
    {
        global $wpdb;
        $wpdb->delete(self::t($table), $where);
    }

    public static function begin(): void
    {
        global $wpdb;
        $wpdb->query('START TRANSACTION');
    }

    public static function commit(): void
    {
        global $wpdb;
        $wpdb->query('COMMIT');
    }

    public static function rollback(): void
    {
        global $wpdb;
        $wpdb->query('ROLLBACK');
    }

    // ---------------------------------------------------------------- profiles

    public static function profile(int $id): ?array
    {
        return self::row('SELECT * FROM ' . self::t('profiles') . ' WHERE id = %d', [$id]);
    }

    /** @return array<int, array> profile id => row */
    public static function profiles_by_id(array $ids): array
    {
        return array_column(self::rows_in('profiles', 'id', $ids), null, 'id');
    }

    public static function profile_by_user(int $userId): ?array
    {
        return self::row('SELECT * FROM ' . self::t('profiles') . ' WHERE wp_user_id = %d', [$userId]);
    }

    /** @param array{role_type?:string,parent?:int,search?:string} $f */
    public static function profiles(array $f = []): array
    {
        global $wpdb;
        [$where, $args] = self::where(['role_type' => $f['role_type'] ?? null, 'parent_studio_id' => $f['parent'] ?? null]);
        if (!empty($f['search'])) {
            $like   = '%' . $wpdb->esc_like($f['search']) . '%';
            $where .= ' AND (full_name LIKE %s OR email LIKE %s OR advisor_code LIKE %s OR phone LIKE %s)';
            array_push($args, $like, $like, $like, $like);
        }
        return self::rows('SELECT * FROM ' . self::t('profiles') . " WHERE {$where} ORDER BY full_name ASC LIMIT 2000", $args);
    }

    public static function advisors_of(int $studioId): array
    {
        return self::profiles(['role_type' => 'vw_advisor', 'parent' => $studioId]);
    }

    public static function email_in_use(string $email, int $exceptProfile = 0): bool
    {
        return (bool) self::row('SELECT id FROM ' . self::t('profiles') . ' WHERE email = %s AND id <> %d', [$email, $exceptProfile]);
    }

    public static function phone_in_use(string $phone, int $exceptProfile = 0): bool
    {
        return (bool) self::row('SELECT id FROM ' . self::t('profiles') . ' WHERE phone = %s AND id <> %d', [$phone, $exceptProfile]);
    }

    public static function code_exists(string $code, int $exceptProfile = 0): bool
    {
        return (bool) self::row('SELECT id FROM ' . self::t('profiles') . ' WHERE advisor_code = %s AND id <> %d', [$code, $exceptProfile]);
    }

    public static function next_code(string $prefix): string
    {
        do {
            $code = $prefix . strtoupper(wp_generate_password(6, false, false));
        } while (self::code_exists($code));
        return $code;
    }

    public static function has_history(int $profileId): bool
    {
        return (bool) self::row(
            'SELECT id FROM ' . self::t('campaign_enrollments') . ' WHERE advisor_id = %d OR studio_id = %d LIMIT 1',
            [$profileId, $profileId]
        );
    }

    // --------------------------------------------------------- campaign, rules

    public static function campaign(int $id): ?array
    {
        return self::row('SELECT * FROM ' . self::t('campaigns') . ' WHERE id = %d', [$id]);
    }

    public static function campaigns(): array
    {
        return self::rows('SELECT * FROM ' . self::t('campaigns') . ' ORDER BY start_date, id');
    }

    /** Programs people can see and work in (not draft, not archived). */
    public static function open_campaigns(): array
    {
        return array_values(array_filter(self::campaigns(), static fn($c) => !in_array($c['status'], ['draft', 'archived'], true)));
    }

    /** The open program that started most recently; before any has started, the first one. */
    public static function default_campaign(): ?array
    {
        $open    = self::open_campaigns();
        $started = array_filter($open, static fn($c) => $c['start_date'] <= \Vorwerk\Portal\Support\Util::now());
        return ($started ? end($started) : ($open[0] ?? self::campaigns()[0] ?? null)) ?: null;
    }

    /** True once a program has enrollments, sales or awards: its rules are then referenced and must not be replaced. */
    public static function campaign_in_use(int $campaignId): bool
    {
        foreach (['campaign_enrollments', 'sales_ledger', 'reward_awards'] as $table) {
            if (self::row('SELECT id FROM ' . self::t($table) . ' WHERE campaign_id = %d LIMIT 1', [$campaignId])) {
                return true;
            }
        }
        return false;
    }

    public static function campaign_by_code(string $code): ?array
    {
        return self::row('SELECT * FROM ' . self::t('campaigns') . ' WHERE campaign_code = %s', [$code]);
    }

    public static function rules(int $campaignId, bool $onlyActive = true): array
    {
        return self::rows('SELECT * FROM ' . self::t('matrix_rules') . ' WHERE campaign_id = %d' . ($onlyActive ? ' AND is_active = 1' : '')
            . ' ORDER BY target_role, priority_order, id', [$campaignId]);
    }

    public static function rule(int $id): ?array
    {
        return self::row('SELECT * FROM ' . self::t('matrix_rules') . ' WHERE id = %d', [$id]);
    }

    // ------------------------------------------------------------- enrollments

    public static function enrollment(int $id): ?array
    {
        return self::row('SELECT * FROM ' . self::t('campaign_enrollments') . ' WHERE id = %d', [$id]);
    }

    public static function enrollment_for(int $campaignId, int $advisorId): ?array
    {
        return self::row('SELECT * FROM ' . self::t('campaign_enrollments') . ' WHERE campaign_id = %d AND advisor_id = %d', [$campaignId, $advisorId]);
    }

    public static function enrollments(int $campaignId, ?int $studioId = null, ?int $advisorId = null): array
    {
        [$where, $args] = self::where(['campaign_id' => $campaignId, 'studio_id' => $studioId, 'advisor_id' => $advisorId]);
        return self::rows('SELECT * FROM ' . self::t('campaign_enrollments') . " WHERE {$where} ORDER BY enroll_date DESC, id DESC", $args);
    }

    /** @return array<int, array> advisor id => their enrollment in this program */
    public static function enrollments_by_advisor(int $campaignId): array
    {
        return array_column(self::enrollments($campaignId), null, 'advisor_id');
    }

    /** The newest enrollment, in any program, that has not been set inactive. */
    public static function live_enrollment(int $advisorId): ?array
    {
        return self::row('SELECT * FROM ' . self::t('campaign_enrollments') . " WHERE advisor_id = %d AND status <> 'inactive' ORDER BY id DESC LIMIT 1", [$advisorId]);
    }

    /** Every enrollment of an Advisor that is not inactive, newest first (an Advisor may be in several programs). */
    public static function live_enrollments_of(int $advisorId): array
    {
        return self::rows('SELECT * FROM ' . self::t('campaign_enrollments') . " WHERE advisor_id = %d AND status <> 'inactive' ORDER BY id DESC", [$advisorId]);
    }

    /** Live enrollments across all open programs. */
    public static function live_enrollments(?int $studioId = null): array
    {
        $ids = array_column(self::open_campaigns(), 'id');
        if (!$ids) {
            return [];
        }
        $where = "status <> 'inactive' AND campaign_id IN (" . implode(',', array_map('intval', $ids)) . ')';
        if ($studioId !== null) {
            $where .= ' AND studio_id = ' . (int) $studioId;
        }
        return self::rows('SELECT * FROM ' . self::t('campaign_enrollments') . " WHERE {$where} ORDER BY enroll_date DESC, id DESC");
    }

    public static function enrollments_of(int $advisorId): array
    {
        return self::rows('SELECT * FROM ' . self::t('campaign_enrollments') . ' WHERE advisor_id = %d ORDER BY id', [$advisorId]);
    }

    /** Locks the profile row until commit, so one Advisor cannot be enrolled twice at the same moment. */
    public static function lock_profile(int $id): void
    {
        self::row('SELECT id FROM ' . self::t('profiles') . ' WHERE id = %d FOR UPDATE', [$id]);
    }

    public static function attachments(int $enrollmentId): array
    {
        return self::enrollment_attachments([$enrollmentId])[$enrollmentId] ?? [];
    }

    /** @return array<int, array[]> enrollment id => attachment rows */
    public static function enrollment_attachments(array $enrollmentIds): array
    {
        return self::group(self::rows_in('enrollment_attachments', 'enrollment_id', $enrollmentIds), 'enrollment_id');
    }

    public static function attachment(int $id): ?array
    {
        return self::row('SELECT * FROM ' . self::t('enrollment_attachments') . ' WHERE id = %d', [$id]);
    }

    // ------------------------------------------------------------------- sales

    /** @return array<int, array[]> sale_id => attachment rows */
    public static function sale_attachments(array $saleIds): array
    {
        return self::group(self::rows_in('sale_attachments', 'sale_id', $saleIds), 'sale_id');
    }

    public static function sale_attachment(int $id): ?array
    {
        return self::row('SELECT * FROM ' . self::t('sale_attachments') . ' WHERE id = %d', [$id]);
    }

    public static function sale(int $id): ?array
    {
        return self::row('SELECT * FROM ' . self::t('sales_ledger') . ' WHERE id = %d', [$id]);
    }

    public static function sales(int $campaignId, ?int $studioId = null, ?int $advisorId = null): array
    {
        [$where, $args] = self::where(['campaign_id' => $campaignId, 'studio_id' => $studioId, 'advisor_id' => $advisorId]);
        return self::rows('SELECT * FROM ' . self::t('sales_ledger') . " WHERE {$where} ORDER BY invoice_date DESC, id DESC LIMIT 5000", $args);
    }

    /**
     * Every sale of a program (or of one studio in it) grouped by Advisor. No row limit: rewards are counted from it.
     *
     * @return array<int, array[]> advisor id => sales, newest first
     */
    public static function sales_by_advisor(int $campaignId, ?int $studioId = null): array
    {
        [$where, $args] = self::where(['campaign_id' => $campaignId, 'studio_id' => $studioId]);
        return self::group(self::rows('SELECT * FROM ' . self::t('sales_ledger') . " WHERE {$where} ORDER BY invoice_date DESC, id DESC", $args), 'advisor_id');
    }

    /** A serial is unique within one program; the same device may be recorded once in each program. */
    public static function serial_exists(int $campaignId, string $serial, int $exceptSale = 0): bool
    {
        return (bool) self::row('SELECT id FROM ' . self::t('sales_ledger') . ' WHERE campaign_id = %d AND serial_no = %s AND id <> %d', [$campaignId, $serial, $exceptSale]);
    }

    // ------------------------------------------------------------------ awards

    public static function award(int $id): ?array
    {
        return self::row('SELECT * FROM ' . self::t('reward_awards') . ' WHERE id = %d', [$id]);
    }

    /** @return array<int, array<int, array>> recipient id => rule id => award row (without names or labels, no row limit) */
    public static function awards_by_recipient(int $campaignId, ?int $recipientId = null): array
    {
        [$where, $args] = self::where(['campaign_id' => $campaignId, 'recipient_profile_id' => $recipientId]);
        $out = [];
        foreach (self::rows('SELECT * FROM ' . self::t('reward_awards') . " WHERE {$where}", $args) as $a) {
            $out[$a['recipient_profile_id']][$a['rule_id']] = $a;
        }
        return $out;
    }

    /** Keeps the Welcome Package reward in step with the enrollment's pending / sent status. */
    public static function sync_welcome_delivery(int $campaignId, int $advisorId, bool $sent): void
    {
        foreach (self::awards($campaignId, null, $advisorId, 'earned') as $a) {
            if ($a['metric_basis'] !== 'enrollment' || $sent === ($a['delivered_at'] !== null)) {
                continue;
            }
            $data = ['delivered_at' => $sent ? \Vorwerk\Portal\Support\Util::today() : null, 'delivery_note' => null];
            self::update('reward_awards', $data, ['id' => $a['id']]);
            Audit::log('award.delivery', 'vw_reward_awards', $a['id'], ['delivered_at' => $a['delivered_at']], $data, null, 'Welcome Package status changed.');
        }
    }

    public static function awards(int $campaignId, ?int $studioId = null, ?int $recipientId = null, ?string $status = null): array
    {
        [$where, $args] = self::where([
            'a.campaign_id' => $campaignId, 'a.studio_id' => $studioId, 'a.recipient_profile_id' => $recipientId, 'a.status' => $status,
        ]);
        return self::rows(
            'SELECT a.*, r.rule_label, r.metric_basis, p.full_name AS recipient_name, p.advisor_code, p.email, p.role_type, s.full_name AS studio_name
             FROM ' . self::t('reward_awards') . ' a
             JOIN ' . self::t('matrix_rules') . ' r ON r.id = a.rule_id
             JOIN ' . self::t('profiles') . ' p ON p.id = a.recipient_profile_id
             LEFT JOIN ' . self::t('profiles') . " s ON s.id = a.studio_id
             WHERE {$where} ORDER BY a.earned_at DESC, a.id DESC LIMIT 5000",
            $args
        );
    }
}
