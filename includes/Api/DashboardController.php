<?php
namespace Vorwerk\Portal\Api;

use Vorwerk\Portal\Data\Audit;
use Vorwerk\Portal\Data\Repository;
use Vorwerk\Portal\Engine\RewardEngine;
use Vorwerk\Portal\Support\Util;

/** Session info, dashboards and reward awards. The engine writes awards; Admin cancels them and records delivery. */
final class DashboardController extends BaseController
{
    public function register(): void
    {
        $this->route('/portal/me', 'GET', [$this, 'me'], [$this, 'can_view']);
        $this->route('/dashboard', 'GET', [$this, 'dashboard'], [$this, 'can_view_subject']);
        $this->route('/reward-awards', 'GET', [$this, 'awards'], [$this, 'can_view_all']);
        $this->route('/reward-awards/(?P<id>\d+)', 'PATCH', [$this, 'cancel'], [$this, 'can_manage']);
        $this->route('/reward-awards/(?P<id>\d+)/delivery', 'PATCH', [$this, 'delivery'], [$this, 'can_manage']);
    }

    public function can_view_subject(\WP_REST_Request $r)
    {
        if ($this->sees_all()) {
            return true;
        }
        $me = $this->profile();
        if (!$me) {
            return $this->auth_error();
        }
        $asked = (int) $r->get_param('advisor_id');
        if (!$asked) {
            return true;
        }
        if ($me['role_type'] === 'vw_advisor') {
            return $asked === $me['id'] ? true : $this->auth_error();
        }
        $a = Repository::profile($asked);
        return ($a && $a['parent_studio_id'] === $me['id']) ? true : $this->auth_error();
    }

    public function me()
    {
        $me       = $this->profile();
        $campaign  = Repository::default_campaign();
        $campaigns = Repository::open_campaigns();
        if ($me && $me['role_type'] === 'vw_advisor' && ($live = Repository::live_enrollment($me['id']))) {
            $mine     = Repository::campaign($live['campaign_id']);
            $campaign = in_array($mine, $campaigns, false) ? $mine : $campaign;
        }
        return rest_ensure_response([
            'profile'  => $me ? $this->public_profile($me) : null,
            'is_admin' => $this->is_admin(),   // may enroll and record sales for any studio
            'is_staff' => $this->sees_all(),   // Admin or Sale Admin: sees every studio
            'name'     => wp_get_current_user()->display_name,
            'email'    => wp_get_current_user()->user_email,
            'studio_name' => $me && $me['role_type'] === 'vw_advisor' && $me['parent_studio_id']
                ? (string) ((Repository::profile((int) $me['parent_studio_id']) ?: [])['full_name'] ?? '')
                : '',
            'studios'  => $this->sees_all()
                ? array_values(array_map(
                    static fn($s) => ['id' => $s['id'], 'name' => $s['full_name'], 'code' => $s['advisor_code']],
                    array_filter(Repository::profiles(['role_type' => 'vw_studio_owner']), static fn($s) => $s['status'] === 'active')
                ))
                : [],
            'campaign' => $campaign ? $this->public_campaign($campaign) : null,
            'campaigns' => array_map([$this, 'public_campaign'], $campaigns),
            'today'    => Util::today(),
        ]);
    }

    private function award_public(array $a): array
    {
        return [
            'id' => $a['id'], 'rule_id' => (int) $a['rule_id'], 'recipient_id' => $a['recipient_profile_id'], 'recipient_name' => $a['recipient_name'],
            'recipient_code' => $a['advisor_code'], 'email' => $a['email'], 'role' => $a['role_type'], 'studio_name' => $a['studio_name'],
            'rule_label' => $a['rule_label'], 'category' => $a['reward_category'], 'item' => $a['reward_item_name'],
            'amount_vnd' => $a['amount_vnd'] === null ? null : (float) $a['amount_vnd'], 'funded_by' => $a['funded_by'],
            'status' => $a['status'], 'earned_at' => substr($a['earned_at'], 0, 10),
        ];
    }

    public function dashboard(\WP_REST_Request $r)
    {
        $campaign = $this->campaign($r);
        if (is_wp_error($campaign)) {
            return $campaign;
        }
        $me      = $this->profile();
        $asked   = (int) $r->get_param('advisor_id');
        $subject = null;
        $studio  = null;
        if ($asked) {
            $subject = Repository::profile($asked);
        } elseif ($me && $me['role_type'] === 'vw_advisor') {
            $subject = $me;
        } elseif ($me) {
            $studio = $me;
        } else {
            $studio = Repository::profile((int) $r->get_param('studio_id'));
        }

        $engine = new RewardEngine();
        $today  = Util::today();
        $price  = 0.0;
        foreach (Repository::rules($campaign['id'], false) as $rule) {
            if ($rule['reward_category'] === 'tm7_device') {
                $price = (float) $rule['reward_unit_cost_excl_vat'];
            }
        }
        $base = ['campaign' => $this->public_campaign($campaign), 'today' => $today, 'tm7_price' => $price];

        if ($subject && $subject['role_type'] === 'vw_advisor') {
            $e = Repository::enrollment_for($campaign['id'], $subject['id']);
            // A Studio Owner does not see what an Advisor did while in another studio.
            $foreign = $e && $me && $me['role_type'] === 'vw_studio_owner' && $e['studio_id'] !== $me['id'];
            if ($foreign) {
                $e = null;
            }
            if ($e) {
                $engine->sync_advisor($campaign['id'], $subject['id']); // keeps expiry current without waiting for cron
                $e = Repository::enrollment($e['id']);
            }
            $sales = $foreign ? [] : Repository::sales($campaign['id'], null, $subject['id']);
            return rest_ensure_response($base + [
                'view'       => 'advisor',
                'advisor'    => $this->public_profile($subject),
                'enrollment' => $e ? [
                    'enroll_date' => $e['enroll_date'], 'window_end_date' => $e['window_end_date'], 'status' => $e['status'],
                    'welcome_package_status' => RewardEngine::welcome_status($e, Repository::rules($campaign['id'], false)), 'orientation_completed' => $e['orientation_completed'],
                    'days_left' => $e['status'] === 'inactive' ? 0 : max(0, Util::days_between($today, $e['window_end_date'])),
                ] : null,
                'rules' => $foreign ? [] : $engine->advisor_lines($campaign['id'], $subject['id']),
                'units' => count(RewardEngine::counted_sales($e, $sales)),
                'sales' => array_map(static fn($s) => [
                    'id' => $s['id'], 'invoice_date' => $s['invoice_date'], 'invoice_no' => $s['invoice_no'],
                    'serial_no' => $s['serial_no'], 'status' => $s['status'], 'counted' => RewardEngine::counts($e, $s),
                ], $sales),
                'awards' => $foreign ? [] : array_map([$this, 'award_public'], Repository::awards($campaign['id'], null, $subject['id'], 'earned')),
            ]);
        }

        if (!$studio || $studio['role_type'] !== 'vw_studio_owner') {
            return $this->invalid([__('Choose a studio or an Advisor.', 'vorwerk-earning-portal')]);
        }

        $enrollments = [];
        foreach (Repository::enrollments($campaign['id'], $studio['id']) as $e) {
            $enrollments[$e['advisor_id']] = $e;
        }
        $sales = [];
        foreach (Repository::sales($campaign['id'], $studio['id']) as $s) {
            $sales[$s['advisor_id']][] = $s;
        }
        $engine->sync_studio($campaign['id'], $studio['id']);
        // Every award in this studio: the owner's voucher and the Advisors' rewards.
        $awards = Repository::awards($campaign['id'], $studio['id'], null, 'earned');
        $tm7    = [];
        foreach ($awards as $a) {
            if ($a['reward_category'] === 'tm7_device') {
                $tm7[$a['recipient_profile_id']] = true;
            }
        }
        $rows  = [];
        $units = 0;
        $rules = Repository::rules($campaign['id'], false);
        foreach (Repository::advisors_of($studio['id']) as $a) {
            $e     = $enrollments[$a['id']] ?? null;
            $count = count(RewardEngine::counted_sales($e, $sales[$a['id']] ?? []));
            $units += $count;
            $rows[] = [
                'id' => $a['id'], 'name' => $a['full_name'], 'code' => $a['advisor_code'], 'active' => $a['status'] === 'active',
                'enrolled' => (bool) $e, 'enroll_date' => $e['enroll_date'] ?? null, 'window_end_date' => $e['window_end_date'] ?? null,
                'days_left' => !$e ? null : ($e['status'] === 'inactive' ? 0 : max(0, Util::days_between($today, $e['window_end_date']))),
                'status' => $e['status'] ?? null, 'welcome_package_status' => $e ? RewardEngine::welcome_status($e, $rules) : null,
                'units' => $count, 'qualified' => isset($tm7[$a['id']]),
            ];
        }
        usort($rows, static fn($x, $y) => [$y['units'], $x['name']] <=> [$x['units'], $y['name']]);

        return rest_ensure_response($base + [
            'view'     => 'studio',
            'studio'   => ['id' => $studio['id'], 'name' => $studio['full_name']],
            'kpis'     => ['enrolled' => count($enrollments), 'units' => $units, 'qualified' => count($tm7)],
            'advisors' => $rows,
            'vouchers' => $engine->studio_lines($campaign['id'], $studio['id']),
            'awards'   => array_map([$this, 'award_public'], $awards),
        ]);
    }

    // ------------------------------------------------------------------ awards

    public function awards(\WP_REST_Request $r)
    {
        $campaign = $this->campaign($r);
        if (is_wp_error($campaign)) {
            return $campaign;
        }
        $status = (string) $r->get_param('status');
        $status = in_array($status, ['earned', 'cancelled'], true) ? $status : null;
        // Delivery is staff only, so it stays out of award_public(), which the portal dashboard shares.
        return rest_ensure_response(array_map(fn($a) => $this->award_public($a) + [
            'delivered_at' => $a['delivered_at'], 'delivery_note' => (string) $a['delivery_note'],
        ], Repository::awards($campaign['id'], null, null, $status)));
    }

    /** Record, correct or (empty delivered_at) undo the delivery of an earned award. */
    public function delivery(\WP_REST_Request $r)
    {
        $a = Repository::award((int) $r['id']);
        if (!$a) {
            return $this->error('vw_not_found', 'Award not found.', 404);
        }
        $raw    = trim((string) $r->get_param('delivered_at'));
        $date   = $raw === '' ? null : Util::date($raw);
        $note   = $date ? mb_substr(sanitize_text_field((string) $r->get_param('note')), 0, 255) : '';
        $note   = $note !== '' ? $note : null;
        $reason = $this->reason($r);
        $errors = [];
        if ($a['status'] !== 'earned') {
            $errors[] = 'Only an earned award can be marked.';
        }
        if ($raw !== '' && (!$date || $date > Util::today())) {
            $errors[] = 'Delivery date must be a valid date, not in the future.';
        }
        if ($raw === '' && $a['delivered_at'] === null) {
            $errors[] = 'This award is not marked as delivered.';
        }
        if ($a['delivered_at'] !== null && $reason === '') {
            $errors[] = 'A reason is required to change a recorded delivery.';
        }
        if ($errors) {
            return $this->invalid($errors);
        }
        $data = ['delivered_at' => $date, 'delivery_note' => $note];
        $old  = ['delivered_at' => $a['delivered_at'], 'delivery_note' => $a['delivery_note']];
        if ($data === $old) {
            return rest_ensure_response(['ok' => true]);
        }
        if (!Repository::update('reward_awards', $data, ['id' => $a['id']])) {
            return $this->error('vw_db', 'The delivery could not be saved.', 500);
        }
        Audit::log('award.delivery', 'vw_reward_awards', $a['id'], $old, $data, null, $reason);

        $rule = Repository::rule($a['rule_id']);
        if ($rule && $rule['metric_basis'] === 'enrollment') {
            $e      = Repository::enrollment_for($a['campaign_id'], $a['recipient_profile_id']);
            $status = $date ? 'sent' : 'pending';
            if ($e && $e['welcome_package_status'] !== $status) {
                Repository::update('campaign_enrollments', ['welcome_package_status' => $status, 'updated_at' => Util::now()], ['id' => $e['id']]);
                Audit::log('enrollment.update', 'vw_campaign_enrollments', $e['id'],
                    ['welcome_package_status' => $e['welcome_package_status']], ['welcome_package_status' => $status], null, 'Reward delivery changed.');
            }
        }
        return rest_ensure_response(['ok' => true]);
    }

    public function cancel(\WP_REST_Request $r)
    {
        $a = Repository::award((int) $r['id']);
        if (!$a) {
            return $this->error('vw_not_found', 'Award not found.', 404);
        }
        $reason = $this->reason($r);
        if ($r->get_param('status') !== 'cancelled' || $reason === '') {
            return $this->invalid(['An award can only be cancelled, and a reason is required.']);
        }
        // updated_by marks an Admin cancellation, which the engine never restores.
        Repository::update('reward_awards', ['status' => 'cancelled', 'updated_by' => get_current_user_id()], ['id' => $a['id']]);
        Audit::log('award.cancel', 'vw_reward_awards', $a['id'], ['status' => $a['status']], ['status' => 'cancelled'], null, $reason);
        return rest_ensure_response(['ok' => true]);
    }
}
