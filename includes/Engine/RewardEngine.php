<?php
namespace Vorwerk\Portal\Engine;

use Vorwerk\Portal\Data\Audit;
use Vorwerk\Portal\Data\Repository;
use Vorwerk\Portal\Support\Util;

/**
 * Qualification engine (spec v4 §3). Rewards are items or vouchers; nothing is calculated in the browser.
 *
 * counted_sales(), evaluate_advisor() and evaluate_studio() are pure (arrays in, arrays out).
 * The sync_* methods load from the database and write wp_vw_reward_awards.
 */
final class RewardEngine
{
    /** A sale counts when it is valid and dated inside the advisor's own window. */
    public static function counts(?array $enrollment, array $sale): bool
    {
        return $enrollment && $sale['status'] === 'valid'
            && $sale['invoice_date'] >= $enrollment['enroll_date']
            && $sale['invoice_date'] <= $enrollment['window_end_date'];
    }

    /** Valid sales dated inside the advisor's own window, oldest first. */
    public static function counted_sales(?array $enrollment, array $sales): array
    {
        if (!$enrollment) {
            return [];
        }
        $out = array_values(array_filter($sales, static fn($s) => self::counts($enrollment, $s)));
        usort($out, static fn($a, $b) => [$a['invoice_date'], (int) ($a['id'] ?? 0)] <=> [$b['invoice_date'], (int) ($b['id'] ?? 0)]);
        return $out;
    }

    /** The enrollment rule (Welcome Package) may limit which enroll dates earn it. */
    public static function enroll_date_eligible(array $rule, string $date): bool
    {
        return (empty($rule['fixed_window_start']) || $date >= $rule['fixed_window_start'])
            && (empty($rule['fixed_window_end']) || $date <= $rule['fixed_window_end']);
    }

    /** What to show for the Welcome Package: pending, sent or not_eligible. One already sent stays sent. */
    public static function welcome_status(array $enrollment, array $rules): string
    {
        if ($enrollment['welcome_package_status'] !== 'sent') {
            if (!empty($enrollment['welcome_excluded'])) {
                return 'not_eligible';
            }
            foreach ($rules as $r) {
                if ($r['metric_basis'] === 'enrollment' && !self::enroll_date_eligible($r, $enrollment['enroll_date'])) {
                    return 'not_eligible';
                }
            }
        }
        return $enrollment['welcome_package_status'];
    }

    /** @return array[] one line per active advisor rule */
    public static function evaluate_advisor(?array $enrollment, array $sales, array $rules, string $today): array
    {
        $counted = self::counted_sales($enrollment, $sales);
        $lines   = [];
        foreach ($rules as $r) {
            if ($r['target_role'] !== 'advisor' || !(int) $r['is_active']) {
                continue;
            }
            $line = [
                'rule_id' => (int) $r['id'], 'label' => $r['rule_label'], 'metric' => $r['metric_basis'], 'category' => $r['reward_category'],
                'reward_item_name' => $r['reward_item_name'], 'funded_by' => $r['reward_funded_by'],
                'threshold' => 1, 'progress' => 0, 'remaining' => 1, 'window_start' => null, 'window_end' => null, 'days_left' => null,
                'achieved' => false, 'achieved_on' => null, 'status' => 'not_enrolled',
            ];
            if ($enrollment) {
                $end = $enrollment['window_end_date'];
                if ($r['metric_basis'] === 'enrollment') {
                    $eligible            = empty($enrollment['welcome_excluded']) && self::enroll_date_eligible($r, $enrollment['enroll_date']);
                    $line['progress']    = (int) $eligible;
                    $line['achieved_on'] = $eligible ? $enrollment['enroll_date'] : null;
                } elseif ($r['metric_basis'] === 'orientation_completed') {
                    $line['progress']    = (int) $enrollment['orientation_completed'];
                    $line['achieved_on'] = $line['progress'] ? $enrollment['enroll_date'] : null;
                } elseif ($r['metric_basis'] === 'personal_units') {
                    // Fixed dates (same for every Advisor) take the place of "days from enroll".
                    if (!empty($r['fixed_window_end'])) {
                        $end = min($end, $r['fixed_window_end']);
                    } elseif ($r['window_days'] !== null) {
                        $end = min($end, Util::add_days($enrollment['enroll_date'], (int) $r['window_days']));
                    }
                    $start               = max($enrollment['enroll_date'], (string) ($r['fixed_window_start'] ?? ''));
                    $in                  = array_values(array_filter($counted, static fn($s) => $s['invoice_date'] >= $start && $s['invoice_date'] <= $end));
                    $line['threshold']   = max(1, (int) $r['min_units']);
                    $line['progress']    = count($in);
                    $line['achieved_on'] = $in[$line['threshold'] - 1]['invoice_date'] ?? null;
                    $line['window_start'] = $start;
                    $line['window_end']  = $end;
                }
                $line['remaining'] = max(0, $line['threshold'] - $line['progress']);
                $line['achieved']  = $line['remaining'] === 0;
                if ($line['achieved']) {
                    $line['status'] = 'achieved';
                } elseif ($r['metric_basis'] === 'enrollment') {
                    $line['status'] = 'not_eligible';
                } elseif (($enrollment['status'] ?? '') === 'inactive') {
                    $line['status'] = 'inactive';
                } elseif ($today <= $end) {
                    $line['status']    = 'in_progress';
                    $line['days_left'] = Util::days_between($today, $end);
                } else {
                    $line['status'] = 'expired';
                }
            }
            $lines[] = $line;
        }
        return self::close_after_completion($lines, $rules);
    }

    /**
     * End of an Advisor's window: enroll date + the longest TM7 window, never past the program end when the program says so.
     * (With several TM7 rules, e.g. a Fast Track, the longest one is the overall window; a TM7 rule with a fixed
     * end date reaches at least that date.)
     */
    public static function window_end(array $campaign, array $rules, string $enrollDate): string
    {
        $days  = 0;
        $fixed = '';
        foreach ($rules as $r) {
            if ($r['reward_category'] !== 'tm7_device' || !(int) $r['is_active']) {
                continue;
            }
            if (!empty($r['fixed_window_end'])) {
                $fixed = max($fixed, $r['fixed_window_end']);
            } elseif ((int) $r['window_days'] > $days) {
                $days = (int) $r['window_days'];
            }
        }
        $end = $days || !$fixed ? Util::add_days($enrollDate, $days ?: 90) : '';
        $end = max($end, $fixed);
        if (!empty($campaign['window_cap_at_end'])) {
            $end = min($end, substr((string) $campaign['end_date'], 0, 10));
        }
        return $end;
    }

    /**
     * A program with more than one TM7 rule (Fast Track + standard) pays the device once: the earliest one wins,
     * the program is then complete and nothing further is earned. Rewards reached on or before that day stay.
     * Single-TM7 programs are returned untouched.
     */
    private static function close_after_completion(array $lines, array $rules): array
    {
        $tm7 = array_filter($lines, static fn($l) => $l['category'] === 'tm7_device');
        if (count($tm7) < 2) {
            return $lines;
        }
        $priority = [];
        foreach ($rules as $r) {
            $priority[(int) $r['id']] = (int) $r['priority_order'];
        }
        $won = array_filter($tm7, static fn($l) => $l['achieved']);
        if (!$won) {
            return $lines;
        }
        usort($won, static fn($a, $b) => [$a['achieved_on'], $priority[$a['rule_id']] ?? 0] <=> [$b['achieved_on'], $priority[$b['rule_id']] ?? 0]);
        $winner = $won[0]['rule_id'];
        $doneOn = $won[0]['achieved_on'];
        foreach ($lines as &$l) {
            if ($l['metric'] === 'enrollment' || $l['metric'] === 'orientation_completed' || $l['rule_id'] === $winner) {
                continue;
            }
            if ($l['category'] === 'tm7_device' || !$l['achieved'] || $l['achieved_on'] > $doneOn) {
                $l['achieved']  = false;
                $l['status']    = 'closed';
                $l['days_left'] = null;
            }
        }
        unset($l);
        return $lines;
    }

    /**
     * Studio Owner rules (voucher).
     * "Expired" and "inactive" enrollments still count: only sales inside the Advisor's own window are counted,
     * and an earned voucher must not be cancelled because the window ran out or the Advisor changed program.
     *
     * @param array[] $recruits each: advisor_id, name, active (bool), enrollment (?array), sales (array[])
     */
    public static function evaluate_studio(array $recruits, array $rules, string $today): array
    {
        $lines = [];
        foreach ($rules as $r) {
            if ($r['target_role'] !== 'studio_owner' || !(int) $r['is_active'] || $r['metric_basis'] !== 'active_advisors_count') {
                continue;
            }
            $need  = max(1, (int) $r['min_units']);
            $units = max(1, (int) $r['qualifier_min_units']);
            $from  = $r['fixed_window_start'];
            $to    = $r['fixed_window_end'];
            $quals = [];
            foreach ($recruits as $rc) {
                $e = $rc['enrollment'] ?? null;
                if (empty($rc['active']) || !$e || !in_array($e['status'], ['active', 'completed', 'expired', 'inactive'], true)) {
                    continue;
                }
                $in = array_values(array_filter(self::counted_sales($e, $rc['sales'] ?? []), static fn($s) => (!$from || $s['invoice_date'] >= $from)
                    && (!$to || $s['invoice_date'] <= $to)));
                if (count($in) >= $units) {
                    $quals[] = ['advisor_id' => (int) $rc['advisor_id'], 'name' => $rc['name'] ?? '', 'on' => $in[$units - 1]['invoice_date']];
                }
            }
            usort($quals, static fn($a, $b) => [$a['on'], $a['advisor_id']] <=> [$b['on'], $b['advisor_id']]);
            $achieved = count($quals) >= $need;
            $lines[]  = [
                'rule_id' => (int) $r['id'], 'label' => $r['rule_label'], 'category' => $r['reward_category'],
                'reward_item_name' => $r['reward_item_name'], 'funded_by' => $r['reward_funded_by'],
                'amount_vnd' => (float) $r['reward_value'], 'needed' => $need, 'qualified' => count($quals),
                'qualified_advisors' => $quals, 'achieved' => $achieved, 'achieved_on' => $achieved ? $quals[$need - 1]['on'] : null,
                'window_start' => $from, 'window_end' => $to,
                'days_left' => $to && $today <= $to ? Util::days_between($today, $to) : null,
            ];
        }
        return $lines;
    }

    // ------------------------------------------------------------- DB loaders

    public function advisor_lines(int $campaignId, int $advisorId): array
    {
        return self::evaluate_advisor(
            Repository::enrollment_for($campaignId, $advisorId),
            Repository::sales($campaignId, null, $advisorId),
            Repository::rules($campaignId),
            Util::today()
        );
    }

    public function studio_lines(int $campaignId, int $studioId): array
    {
        $byAdvisor = [];
        foreach (Repository::sales($campaignId, $studioId) as $s) {
            $byAdvisor[$s['advisor_id']][] = $s;
        }
        $recruits = [];
        foreach (Repository::enrollments($campaignId, $studioId) as $e) {
            $p = Repository::profile($e['advisor_id']);
            if (!$p) {
                continue;
            }
            $recruits[] = [
                'advisor_id' => $p['id'], 'name' => $p['full_name'], 'active' => $p['status'] === 'active',
                'enrollment' => $e, 'sales' => $byAdvisor[$p['id']] ?? [],
            ];
        }
        return self::evaluate_studio($recruits, Repository::rules($campaignId), Util::today());
    }

    /**
     * Joining a program that has a welcome gift: someone who was already given one gets no second gift;
     * a gift still pending in an earlier program is cancelled and replaced by this one.
     */
    public function settle_welcome(int $enrollmentId): void
    {
        $new   = Repository::enrollment($enrollmentId);
        $rules = array_filter(Repository::rules($new['campaign_id']), static fn($r) => $r['metric_basis'] === 'enrollment'
            && self::enroll_date_eligible($r, $new['enroll_date']));
        if (!$rules) {
            return;
        }
        if (Repository::welcome_delivered($new['advisor_id'])) {
            Repository::update('campaign_enrollments', ['welcome_excluded' => 1], ['id' => $new['id']]);
            return;
        }
        foreach (Repository::enrollments_of($new['advisor_id']) as $old) {
            if ($old['id'] === $new['id'] || $old['welcome_excluded']) {
                continue;
            }
            Repository::update('campaign_enrollments', ['welcome_excluded' => 1], ['id' => $old['id']]);
            foreach (Repository::awards($old['campaign_id'], null, $old['advisor_id'], 'earned') as $a) {
                if ($a['metric_basis'] === 'enrollment') {
                    // updated_by marks a deliberate cancellation, which the engine never restores.
                    Repository::update('reward_awards', ['status' => 'cancelled', 'updated_by' => get_current_user_id()], ['id' => $a['id']]);
                    Audit::log('award.cancel', 'vw_reward_awards', $a['id'], ['status' => 'earned'], ['status' => 'cancelled'], null, 'Replaced by the welcome gift of a new program.');
                }
            }
        }
    }

    /** completed = qualified for the device; expired = window over without qualifying. */
    private function refresh_enrollment(array $enrollment, array $lines): void
    {
        $done   = (bool) array_filter($lines, static fn($l) => $l['category'] === 'tm7_device' && $l['achieved']);
        $status = $done ? 'completed' : (Util::today() > $enrollment['window_end_date'] ? 'expired' : 'active');
        if ($status !== $enrollment['status']) {
            Repository::update('campaign_enrollments', ['status' => $status, 'updated_at' => Util::now()], ['id' => $enrollment['id']]);
        }
    }

    /**
     * Bring one recipient's awards in line with the evaluation.
     * A system cancellation (updated_by NULL) can be restored; an Admin cancellation never is.
     */
    private function write_awards(int $campaignId, int $profileId, int $studioId, array $lines): void
    {
        $existing = [];
        foreach (Repository::awards($campaignId, null, $profileId) as $a) {
            $existing[$a['rule_id']] = $a;
        }
        foreach ($lines as $line) {
            $row = $existing[$line['rule_id']] ?? null;
            if ($line['achieved']) {
                if (!$row) {
                    $rule = Repository::rule($line['rule_id']);
                    $id   = Repository::insert('reward_awards', [
                        'campaign_id' => $campaignId, 'rule_id' => $rule['id'], 'recipient_profile_id' => $profileId, 'studio_id' => $studioId,
                        'funded_by' => $rule['reward_funded_by'], 'reward_category' => $rule['reward_category'],
                        'reward_item_name' => $rule['reward_item_name'],
                        'amount_vnd' => $rule['reward_category'] === 'tm7_device' ? $rule['reward_unit_cost_excl_vat'] : $rule['reward_value'],
                        'status' => 'earned', 'earned_at' => $line['achieved_on'] . ' 00:00:00',
                    ]);
                    if ($id) {
                        Audit::log('award.earned', 'vw_reward_awards', $id, null, ['recipient' => $profileId, 'rule' => $rule['rule_label']]);
                        \Vorwerk\Portal\Notify\Notifier::award_earned($id);
                    }
                } elseif ($row['status'] === 'cancelled' && $row['updated_by'] === null) {
                    Repository::update('reward_awards', ['status' => 'earned', 'earned_at' => $line['achieved_on'] . ' 00:00:00'], ['id' => $row['id']]);
                    Audit::log('award.restored', 'vw_reward_awards', $row['id'], ['status' => 'cancelled'], ['status' => 'earned']);
                }
            } elseif ($row && $row['status'] === 'earned' && empty($row['delivered_at'])) {
                // A reward already handed over is never cancelled by the system; Admin can cancel it.
                Repository::update('reward_awards', ['status' => 'cancelled'], ['id' => $row['id']]);
                Audit::log('award.cancelled', 'vw_reward_awards', $row['id'], ['status' => 'earned'], ['status' => 'cancelled'], null, 'Condition no longer met.');
            }
        }
    }

    public function sync_studio(int $campaignId, int $studioId): void
    {
        $this->write_awards($campaignId, $studioId, $studioId, $this->studio_lines($campaignId, $studioId));
    }

    /** Re-check one advisor and the studio above them. An inactive enrollment is frozen: nothing earned or cancelled. */
    public function sync_advisor(int $campaignId, int $advisorId): void
    {
        $e = Repository::enrollment_for($campaignId, $advisorId);
        if (!$e) {
            return;
        }
        if ($e['status'] !== 'inactive') {
            $lines = $this->advisor_lines($campaignId, $advisorId);
            $this->refresh_enrollment($e, $lines);
            $this->write_awards($campaignId, $advisorId, $e['studio_id'], $lines);
        }
        $this->sync_studio($campaignId, $e['studio_id']);
    }

    public function sync_all(int $campaignId): void
    {
        $studios = [];
        foreach (Repository::enrollments($campaignId) as $e) {
            if ($e['status'] !== 'inactive') {
                $lines = $this->advisor_lines($campaignId, $e['advisor_id']);
                $this->refresh_enrollment($e, $lines);
                $this->write_awards($campaignId, $e['advisor_id'], $e['studio_id'], $lines);
            }
            $studios[$e['studio_id']] = true;
        }
        foreach (array_keys($studios) as $studioId) {
            $this->sync_studio($campaignId, $studioId);
        }
    }
}
