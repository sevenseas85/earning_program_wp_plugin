<?php
namespace Vorwerk\Portal\Database;

/** Tables of spec v4 §4, the DEC2026-TM7 seed (§4.1) and the FEB2027-TM7 and JAN2027-TM7 seeds. */
final class Schema
{
    public const DEC_CODE = 'DEC2026-TM7';
    public const FEB_CODE = 'FEB2027-TM7';
    public const JAN_CODE = 'JAN2027-TM7';
    /** Made in wp-admin with "Copy this program" (2.11.0); its code may differ per site, so the name is a fallback. */
    public const SPECIAL_JAN_CODE = '012027ONLY';
    public const SPECIAL_JAN_NAME = 'QUÀ TẶNG ĐẶC BIỆT THÁNG 1 2027';

    public static function table(string $name): string
    {
        global $wpdb;
        return $wpdb->prefix . 'vw_' . $name;
    }

    public static function install(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $opts = 'ENGINE=InnoDB ' . $wpdb->get_charset_collate();
        $ts   = 'datetime NOT NULL DEFAULT CURRENT_TIMESTAMP';
        $up   = 'datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP';

        $tables = [
            'profiles' => "  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  wp_user_id bigint(20) unsigned NOT NULL,
  role_type enum('vw_admin','vw_studio_owner','vw_advisor','vw_sale_admin') NOT NULL DEFAULT 'vw_advisor',
  parent_studio_id bigint(20) unsigned DEFAULT NULL,
  advisor_code varchar(50) DEFAULT NULL,
  first_name varchar(80) NOT NULL,
  last_name varchar(80) NOT NULL,
  full_name varchar(160) NOT NULL,
  dob date DEFAULT NULL,
  email varchar(190) DEFAULT NULL,
  phone varchar(30) DEFAULT NULL,
  join_date date DEFAULT NULL,
  status enum('active','inactive') NOT NULL DEFAULT 'active',
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at {$ts},
  updated_at {$up},
  PRIMARY KEY  (id),
  UNIQUE KEY idx_wp_user_id (wp_user_id),
  UNIQUE KEY idx_email (email),
  UNIQUE KEY idx_advisor_code (advisor_code),
  KEY idx_phone (phone),
  KEY idx_parent_studio (parent_studio_id),
  KEY idx_role_status (role_type,status)",

            'campaigns' => "  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  campaign_code varchar(50) NOT NULL,
  campaign_name varchar(255) NOT NULL,
  base_unit_value decimal(15,2) NOT NULL DEFAULT 0.00,
  start_date datetime NOT NULL,
  end_date datetime NOT NULL,
  enroll_open_date date DEFAULT NULL,
  enroll_close_date date DEFAULT NULL,
  lock_date datetime DEFAULT NULL,
  enroll_period_strict tinyint(1) NOT NULL DEFAULT 0,
  window_cap_at_end tinyint(1) NOT NULL DEFAULT 0,
  enroll_backdate_days int(10) unsigned DEFAULT NULL,
  status enum('draft','active','locked','archived') NOT NULL DEFAULT 'draft',
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at {$ts},
  updated_at {$up},
  PRIMARY KEY  (id),
  UNIQUE KEY idx_campaign_code (campaign_code),
  KEY idx_status_dates (status,start_date,end_date)",

            'campaign_enrollments' => "  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  campaign_id bigint(20) unsigned NOT NULL,
  advisor_id bigint(20) unsigned NOT NULL,
  studio_id bigint(20) unsigned NOT NULL,
  program_option enum('option_a_december') NOT NULL DEFAULT 'option_a_december',
  enroll_date date NOT NULL,
  contract_signed_date date NOT NULL,
  window_end_date date NOT NULL,
  orientation_completed tinyint(1) NOT NULL DEFAULT 0,
  welcome_package_status enum('pending','sent') NOT NULL DEFAULT 'pending',
  status enum('active','completed','expired','inactive') NOT NULL DEFAULT 'active',
  welcome_excluded tinyint(1) NOT NULL DEFAULT 0,
  submitted_by bigint(20) unsigned NOT NULL,
  created_at {$ts},
  updated_at {$up},
  PRIMARY KEY  (id),
  UNIQUE KEY idx_campaign_advisor (campaign_id,advisor_id),
  KEY idx_studio_option (studio_id,program_option),
  KEY idx_enroll_date (enroll_date),
  KEY idx_window_end (window_end_date)",

            'enrollment_attachments' => "  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  enrollment_id bigint(20) unsigned NOT NULL,
  original_name varchar(255) NOT NULL,
  stored_path varchar(500) NOT NULL,
  mime_type varchar(100) NOT NULL,
  file_size int(10) unsigned NOT NULL,
  sha256 char(64) NOT NULL,
  uploaded_by bigint(20) unsigned NOT NULL,
  created_at {$ts},
  PRIMARY KEY  (id),
  KEY idx_enrollment (enrollment_id)",

            // 2.7.0: invoice files of a sale. One upload is stored once and linked to every sale row (serial) of that invoice.
            'sale_attachments' => "  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  sale_id bigint(20) unsigned NOT NULL,
  original_name varchar(255) NOT NULL,
  stored_path varchar(500) NOT NULL,
  mime_type varchar(100) NOT NULL,
  file_size int(10) unsigned NOT NULL,
  sha256 char(64) NOT NULL,
  uploaded_by bigint(20) unsigned NOT NULL,
  created_at {$ts},
  PRIMARY KEY  (id),
  KEY idx_sale (sale_id)",

            'matrix_rules' => "  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  campaign_id bigint(20) unsigned NOT NULL,
  rule_label varchar(150) NOT NULL,
  target_role enum('advisor','studio_owner') NOT NULL,
  program_option enum('all','option_a_december') NOT NULL DEFAULT 'all',
  metric_basis enum('personal_units','downline_total_units','combined_units','active_advisors_count','orientation_completed','enrollment') NOT NULL DEFAULT 'personal_units',
  qualifier_min_units int(10) unsigned NOT NULL DEFAULT 0,
  min_units int(10) unsigned NOT NULL DEFAULT 0,
  max_units int(10) unsigned DEFAULT NULL,
  window_days int(10) unsigned DEFAULT NULL,
  fixed_window_start date DEFAULT NULL,
  fixed_window_end date DEFAULT NULL,
  calculation_mode enum('fixed_per_unit','flat_bonus','percentage_of_base','formula_expr') NOT NULL,
  reward_category enum('cash_vnd','tm7_device','voucher_vnd','milestone_gift') NOT NULL DEFAULT 'cash_vnd',
  reward_item_name varchar(150) DEFAULT NULL,
  reward_funded_by enum('vvn','studio_owner') NOT NULL DEFAULT 'vvn',
  reward_unit_cost_excl_vat decimal(15,2) DEFAULT NULL,
  max_awards_per_recipient int(10) unsigned DEFAULT NULL,
  tier_behavior enum('bracket_only','progressive_slice','cumulative_stack') NOT NULL DEFAULT 'bracket_only',
  reward_value decimal(15,4) NOT NULL DEFAULT 0.0000,
  formula_expression varchar(255) DEFAULT NULL,
  priority_order int(10) unsigned NOT NULL DEFAULT 10,
  is_active tinyint(1) NOT NULL DEFAULT 1,
  created_at {$ts},
  updated_at {$up},
  PRIMARY KEY  (id),
  KEY idx_campaign_role (campaign_id,target_role,is_active,priority_order),
  KEY idx_option_window (program_option,window_days)",

            'sales_ledger' => "  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  campaign_id bigint(20) unsigned NOT NULL,
  advisor_id bigint(20) unsigned NOT NULL,
  studio_id bigint(20) unsigned NOT NULL,
  invoice_date date NOT NULL,
  invoice_no varchar(50) NOT NULL,
  serial_no varchar(50) NOT NULL,
  product_model varchar(30) NOT NULL DEFAULT 'TM7',
  status enum('valid','voided') NOT NULL DEFAULT 'valid',
  notes varchar(255) DEFAULT NULL,
  created_by bigint(20) unsigned NOT NULL,
  updated_by bigint(20) unsigned DEFAULT NULL,
  created_at {$ts},
  updated_at {$up},
  PRIMARY KEY  (id),
  UNIQUE KEY idx_campaign_serial (campaign_id,serial_no),
  KEY idx_serial_no_any (serial_no),
  KEY idx_campaign_advisor_date (campaign_id,advisor_id,invoice_date),
  KEY idx_campaign_studio (campaign_id,studio_id),
  KEY idx_invoice_no (invoice_no)",

            'reward_awards' => "  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  campaign_id bigint(20) unsigned NOT NULL,
  rule_id bigint(20) unsigned NOT NULL,
  recipient_profile_id bigint(20) unsigned NOT NULL,
  studio_id bigint(20) unsigned NOT NULL,
  funded_by enum('vvn','studio_owner') NOT NULL DEFAULT 'vvn',
  reward_category enum('cash_vnd','tm7_device','voucher_vnd','milestone_gift') NOT NULL,
  reward_item_name varchar(150) DEFAULT NULL,
  amount_vnd decimal(15,2) DEFAULT NULL,
  status enum('earned','cancelled') NOT NULL DEFAULT 'earned',
  earned_at {$ts},
  updated_by bigint(20) unsigned DEFAULT NULL,
  delivered_at date DEFAULT NULL,
  delivery_note varchar(255) DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY idx_one_award (campaign_id,rule_id,recipient_profile_id),
  KEY idx_studio_status (studio_id,status)",

            'audit_logs' => "  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  action_type varchar(60) NOT NULL,
  target_table varchar(60) NOT NULL,
  record_id bigint(20) unsigned NOT NULL,
  old_value longtext DEFAULT NULL,
  new_value longtext DEFAULT NULL,
  reason varchar(255) DEFAULT NULL,
  ip_address varchar(45) DEFAULT NULL,
  created_at {$ts},
  PRIMARY KEY  (id),
  KEY idx_target (target_table,record_id),
  KEY idx_user_time (user_id,created_at)",

            // 2.6.0: what happened (new enrollment, reward earned) and whether the email went out.
            'notifications' => "  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  event varchar(40) NOT NULL,
  campaign_id bigint(20) unsigned DEFAULT NULL,
  studio_id bigint(20) unsigned DEFAULT NULL,
  profile_id bigint(20) unsigned DEFAULT NULL,
  record_id bigint(20) unsigned NOT NULL DEFAULT 0,
  title varchar(255) NOT NULL,
  body text NOT NULL,
  email_status enum('sent','failed','off') NOT NULL DEFAULT 'off',
  email_to text DEFAULT NULL,
  created_at {$ts},
  PRIMARY KEY  (id),
  UNIQUE KEY idx_event_record (event,record_id),
  KEY idx_studio (studio_id,id),
  KEY idx_profile (profile_id,id)",

            'notification_reads' => "  user_id bigint(20) unsigned NOT NULL,
  notification_id bigint(20) unsigned NOT NULL,
  read_at {$ts},
  PRIMARY KEY  (user_id,notification_id)",
        ];

        foreach ($tables as $name => $body) {
            dbDelta('CREATE TABLE ' . self::table($name) . " (\n{$body}\n) {$opts};");
        }
        self::migrate_serial_per_program();
    }

    /** True when a table has an index of that name. */
    private static function has_index(string $table, string $index): bool
    {
        global $wpdb;
        return (bool) $wpdb->get_row($wpdb->prepare('SHOW INDEX FROM ' . self::table($table) . ' WHERE Key_name = %s', $index));
    }

    /**
     * 2.11.0: a serial is unique within one program, so the same device can be recorded once in each program.
     * dbDelta never drops an index, so the old site-wide unique key is dropped here (once the new one exists).
     */
    public static function migrate_serial_per_program(): void
    {
        global $wpdb;
        if (self::has_index('sales_ledger', 'idx_serial_no') && self::has_index('sales_ledger', 'idx_campaign_serial')) {
            $wpdb->query('ALTER TABLE ' . self::table('sales_ledger') . ' DROP INDEX idx_serial_no');
        }
    }

    /** True when the columns added in 2.4.0, 2.6.0 and 2.7.0 and the 2.11.0 serial index exist, so a failed upgrade is retried rather than recorded. */
    public static function ready(): bool
    {
        global $wpdb;
        $has = static function (string $table, string $column) use ($wpdb): ?string {
            $row = $wpdb->get_row($wpdb->prepare('SHOW COLUMNS FROM ' . self::table($table) . ' LIKE %s', $column));
            return $row ? (string) $row->Type : null;
        };

        return $has('campaigns', 'enroll_period_strict') !== null
            && $has('campaigns', 'window_cap_at_end') !== null
            && $has('campaigns', 'enroll_backdate_days') !== null
            && $has('campaign_enrollments', 'welcome_excluded') !== null
            && strpos((string) $has('campaign_enrollments', 'status'), "'inactive'") !== false
            && strpos((string) $has('profiles', 'role_type'), "'vw_sale_admin'") !== false
            && $has('notifications', 'email_status') !== null
            && $has('notification_reads', 'read_at') !== null
            && $has('sale_attachments', 'sha256') !== null
            && self::has_index('sales_ledger', 'idx_campaign_serial')
            && !self::has_index('sales_ledger', 'idx_serial_no');
    }

    /** 2.9.0: Studio Owners stop enrolling after 16/01/2027 in the January program. Only if Admin has not changed it. */
    public static function set_jan_enroll_expiry(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . self::table('campaigns') . ' SET enroll_close_date = %s WHERE campaign_code = %s AND enroll_close_date = %s',
            '2027-01-16', self::JAN_CODE, '2027-04-15'
        ));
    }

    /**
     * 2.10.0: the January Fast Track runs 01/01–28/02/2027 for every Advisor instead of 45 days from enrollment.
     * Only if Admin has not changed the rule; the label is renamed only if it is still the seeded one.
     */
    public static function set_jan_fast_track_dates(): void
    {
        global $wpdb;
        $rules     = self::table('matrix_rules');
        $campaigns = self::table('campaigns');
        $wpdb->query($wpdb->prepare(
            "UPDATE {$rules} r JOIN {$campaigns} c ON c.id = r.campaign_id
             SET r.rule_label = IF(r.rule_label = %s, %s, r.rule_label),
                 r.window_days = NULL, r.fixed_window_start = %s, r.fixed_window_end = %s, r.updated_at = %s
             WHERE c.campaign_code = %s AND r.metric_basis = 'personal_units' AND r.reward_category = 'tm7_device'
               AND r.window_days = 45 AND r.fixed_window_start IS NULL AND r.fixed_window_end IS NULL",
            'Fast Track: bán 4 TM7 trong 45 ngày', 'Fast Track: bán 4 TM7 từ 01/01 đến 28/02/2027',
            '2027-01-01', '2027-02-28', current_time('mysql'), self::JAN_CODE
        ));
    }

    /** The January program's id, or 0. */
    public static function jan_campaign_id(): int
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM ' . self::table('campaigns') . ' WHERE campaign_code = %s', self::JAN_CODE));
    }

    /** "QUÀ TẶNG ĐẶC BIỆT THÁNG 1 2027": by code, else by name; 0 when the site has no such program. */
    public static function special_jan_campaign_id(): int
    {
        global $wpdb;
        $t = self::table('campaigns');
        return (int) ($wpdb->get_var($wpdb->prepare("SELECT id FROM {$t} WHERE campaign_code = %s", self::SPECIAL_JAN_CODE))
            ?: $wpdb->get_var($wpdb->prepare("SELECT id FROM {$t} WHERE campaign_name = %s ORDER BY id LIMIT 1", self::SPECIAL_JAN_NAME)));
    }

    /**
     * 2.11.1, this program only: enrollments made before its settings were final kept an old window end.
     * Recalculate it with the current settings (never past the program end). Returns the number changed.
     */
    public static function fix_special_jan_windows(int $campaignId): int
    {
        $campaign = \Vorwerk\Portal\Data\Repository::campaign($campaignId);
        if (!$campaign) {
            return 0;
        }
        $rules   = \Vorwerk\Portal\Data\Repository::rules($campaignId);
        $changed = 0;
        foreach (\Vorwerk\Portal\Data\Repository::enrollments($campaignId) as $e) {
            $end = \Vorwerk\Portal\Engine\RewardEngine::window_end($campaign, $rules, $e['enroll_date']);
            if ($end === $e['window_end_date']) {
                continue;
            }
            \Vorwerk\Portal\Data\Repository::update('campaign_enrollments', ['window_end_date' => $end, 'updated_at' => current_time('mysql')], ['id' => $e['id']]);
            \Vorwerk\Portal\Data\Audit::log('enrollment.window', 'vw_campaign_enrollments', (int) $e['id'],
                ['window_end_date' => $e['window_end_date']], ['window_end_date' => $end], null, '2.11.1: window end follows the program end');
            $changed++;
        }
        return $changed;
    }

    /** Welcome Packages marked "sent" before delivery was tracked on the award (idempotent). */
    public static function backfill_delivery(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . self::table('reward_awards') . ' a
             JOIN ' . self::table('matrix_rules') . ' r ON r.id = a.rule_id
             JOIN ' . self::table('campaign_enrollments') . " e ON e.campaign_id = a.campaign_id AND e.advisor_id = a.recipient_profile_id
             SET a.delivered_at = DATE(e.updated_at), a.delivery_note = %s
             WHERE r.metric_basis = 'enrollment' AND e.welcome_package_status = 'sent' AND a.status = 'earned' AND a.delivered_at IS NULL",
            'From Welcome Package status'
        ));
    }

    /** 2.3.0: no Welcome Package for Advisors enrolled after December 2026 (Admin can change it under Campaign). */
    public static function set_welcome_cutoff(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . self::table('matrix_rules') . ' r JOIN ' . self::table('campaigns') . " c ON c.id = r.campaign_id
             SET r.fixed_window_end = '2026-12-31'
             WHERE c.campaign_code = %s AND r.metric_basis = 'enrollment' AND r.fixed_window_end IS NULL",
            self::DEC_CODE
        ));
    }

    /** Seed each program and its rules once. An existing program is never touched again. */
    public static function seed(): void
    {
        self::seed_campaign([
            'campaign_code'     => self::DEC_CODE,
            'campaign_name'     => 'Chương trình Earning tháng 12 (TM7)',
            'start_date'        => '2026-12-01 00:00:00',
            'end_date'          => '2027-02-28 23:59:59',
            'enroll_open_date'  => '2026-12-01',
            'enroll_close_date' => '2026-12-31',
            'lock_date'         => '2027-04-01 00:00:00',
            'status'            => 'active',
        ], self::december_rules());

        // Draft: Admin names the welcome gift and activates it under Campaign & Rules.
        self::seed_campaign([
            'campaign_code'        => self::FEB_CODE,
            'campaign_name'        => 'Chương trình Earning tháng 2/2027 (TM7)',
            'start_date'           => '2027-02-01 00:00:00',
            'end_date'             => '2027-04-14 23:59:59',
            'enroll_open_date'     => '2027-02-01',
            'enroll_close_date'    => '2027-02-28',
            'enroll_period_strict' => 1,
            'lock_date'            => '2027-05-15 00:00:00',
            'status'               => 'draft',
        ], [
            ['Quà chào mừng', 'advisor', 'enrollment', 0, 0, null, null, null, 'milestone_gift', null, 'vvn', 0, null, 0, 10],
            ['Bán 4 TM7 trong 45 ngày: đủ điều kiện nhận 1 TM7', 'advisor', 'personal_units', 4, 0, 45, null, null, 'tm7_device', '1 Thermomix TM7', 'studio_owner', 1, 29700000, 1, 20],
            ['Thưởng Studio Owner', 'studio_owner', 'active_advisors_count', 2, 1, null, null, null, 'voucher_vnd', null, 'vvn', 0, null, 0, 10],
        ]);

        // Draft: Admin activates it under Campaign & Rules. Windows end at the program end; Studio Owners enter at most 10 days back.
        self::seed_campaign([
            'campaign_code'        => self::JAN_CODE,
            'campaign_name'        => 'Chương trình Earning tháng 1/2027 (TM7)',
            'start_date'           => '2027-01-01 00:00:00',
            'end_date'             => '2027-04-15 23:59:59',
            'enroll_open_date'     => '2027-01-01',
            'enroll_close_date'    => '2027-01-16',
            'enroll_period_strict' => 1,
            'window_cap_at_end'    => 1,
            'enroll_backdate_days' => 10,
            'lock_date'            => '2027-05-15 00:00:00',
            'status'               => 'draft',
        ], [
            ['Tham gia và hoàn tất đăng ký', 'advisor', 'enrollment', 0, 0, null, '2027-01-01', '2027-01-31', 'milestone_gift', 'Bộ quà chào mừng', 'vvn', 200000, null, 1, 10],
            ['Fast Track: bán 4 TM7 từ 01/01 đến 28/02/2027', 'advisor', 'personal_units', 4, 0, null, '2027-01-01', '2027-02-28', 'tm7_device', '1 Thermomix TM7', 'studio_owner', 1, 29700000, 1, 15],
            ['Bán 6 TM7 trong 90 ngày', 'advisor', 'personal_units', 6, 0, 90, null, null, 'tm7_device', '1 Thermomix TM7', 'studio_owner', 1, 29700000, 1, 20],
            ['Bán 1 TM7 trong 60 ngày', 'advisor', 'personal_units', 1, 0, 60, null, null, 'milestone_gift', 'Hộp cơm giữ nhiệt', 'vvn', 1000000, null, 1, 30],
            ['Bán 2 TM7 trong 60 ngày', 'advisor', 'personal_units', 2, 0, 60, null, null, 'milestone_gift', 'Vali', 'vvn', 2500000, null, 1, 40],
            ['2 Tư vấn viên mới, mỗi người bán ít nhất 1 TM7 trong tháng 1', 'studio_owner', 'active_advisors_count', 2, 1, null, '2027-01-01', '2027-01-31', 'voucher_vnd', 'Phiếu quà tặng 2.500.000 VND', 'vvn', 2500000, null, 1, 10],
        ]);
    }

    private static function december_rules(): array
    {
        return [
            ['Bộ quà chào mừng', 'advisor', 'enrollment', 0, 0, null, null, '2026-12-31', 'milestone_gift', 'Tạp dề + túi gấp', 'vvn', 200000, null, 1, 10],
            ['Bán 6 TM7 trong 90 ngày: đủ điều kiện nhận 1 TM7', 'advisor', 'personal_units', 6, 0, 90, null, null, 'tm7_device', '1 Thermomix TM7', 'studio_owner', 1, 29700000, 1, 20],
            ['2 Tư vấn viên, mỗi người bán ít nhất 1 TM7 trong tháng 12', 'studio_owner', 'active_advisors_count', 2, 1, 90, '2026-12-01', '2026-12-31', 'voucher_vnd', 'Phiếu quà tặng 2.500.000 VND', 'vvn', 2500000, null, 1, 10],
            ['Bán 1 máy trong 60 ngày', 'advisor', 'personal_units', 1, 0, 60, null, null, 'milestone_gift', 'Vinh danh + ly giữ nhiệt', 'vvn', 200000, null, 0, 30],
            ['Bán 2 máy trong 60 ngày', 'advisor', 'personal_units', 2, 0, 60, null, null, 'milestone_gift', 'Tai nghe', 'vvn', 1500000, null, 0, 40],
        ];
    }

    private static function seed_campaign(array $campaign, array $seed): void
    {
        global $wpdb;
        $campaigns = self::table('campaigns');
        $rules     = self::table('matrix_rules');
        if ($wpdb->get_var($wpdb->prepare("SELECT id FROM {$campaigns} WHERE campaign_code = %s", $campaign['campaign_code']))) {
            return;
        }
        $now = current_time('mysql');
        $wpdb->insert($campaigns, $campaign + ['created_by' => get_current_user_id(), 'created_at' => $now, 'updated_at' => $now]);
        $campaignId = (int) $wpdb->insert_id;
        if (!$campaignId) {
            return;
        }

        $base = [
            'campaign_id' => $campaignId, 'program_option' => 'option_a_december', 'calculation_mode' => 'flat_bonus',
            'max_awards_per_recipient' => 1, 'created_at' => $now, 'updated_at' => $now,
        ];
        foreach ($seed as [$label, $role, $metric, $min, $qualifier, $window, $from, $to, $category, $item, $funder, $value, $cost, $active, $priority]) {
            $wpdb->insert($rules, $base + [
                'rule_label' => $label, 'target_role' => $role, 'metric_basis' => $metric, 'min_units' => $min,
                'qualifier_min_units' => $qualifier, 'window_days' => $window, 'fixed_window_start' => $from,
                'fixed_window_end' => $to, 'reward_category' => $category, 'reward_item_name' => $item,
                'reward_funded_by' => $funder, 'reward_value' => $value, 'reward_unit_cost_excl_vat' => $cost,
                'is_active' => $active, 'priority_order' => $priority,
            ]);
        }
    }
}
