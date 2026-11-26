<?php
namespace Vorwerk\Portal\Api;

use Vorwerk\Portal\Data\Audit;
use Vorwerk\Portal\Data\Repository;
use Vorwerk\Portal\Engine\RewardEngine;
use Vorwerk\Portal\Support\Util;

/** Session info, dashboards and reward awards. Awards are only ever written by the engine or cancelled by Admin. */
final class DashboardController extends BaseController
{
    public function register(): void
    {
        $this->route('/portal/me', 'GET', [$this, 'me'], [$this, 'can_view']);
        $this->route('/dashboard', 'GET', [$this, 'dashboard'], [$this, 'can_view_subject']);
        $this->route('/reward-awards', 'GET', [$this, 'awards'], [$this, 'can_manage']);
        $this->route('/reward-awards/(?P<id>\d+)', 'PATCH', [$this, 'cancel'], [$this, 'can_manage']);
    }

    public function can_view_subject(\WP_REST_Request $r)
    {
        if ($this->is_admin()) {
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
        $campaign = Repository::current_campaign();
        return rest_ensure_response([
            'profile'  => $me ? $this->public_profile($me) : null,
            'is_admin' => $this->is_admin(),
            'name'     => wp_get_current_user()->display_name,
            'studios'  => $this->is_admin()
                ? array_values(array_map(
                    static fn($s) => ['id' => $s['id'], 'name' => $s['full_name'], 'code' => $s['advisor_code']],
                    array_filter(Repository::profiles(['role_type' => 'vw_studio_owner']), static fn($s) => $s['status'] === 'active')
                ))
                : [],
            'campaign' => $campaign ? $this->public_campaign($campaign) : null,
            'today'    => Util::today(),
        ]);
    }

    private function award_public(array $a): array
    {
        return [
            'id' => $a['id'], 'recipient_id' => $a['recipient_profile_id'], 'recipient_name' => $a['recipient_name'],
            'recipient_code' => $a['advisor_code'], 'email' => $a['email'], 'role' => $a['role_type'], 'studio_name' => $a['studio_name'],
            'rule_label' => $a['rule_label'], 'category' => $a['reward_category'], 'item' => $a['reward_item_name'],
            'amount_vnd' => $a['amount_vnd'] === null ? null : (float) $a['amount_vnd'], 'funded_by' => $a['funded_by'],
            'status' => $a['status'], 'earned_at' => substr($a['earned_at'], 0, 10),
        ];
    }

    public function dashboard(\WP_REST_Request $r)
    {
        $campaign = $this->campaign();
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
            if ($e) {
                $engine->sync_advisor($campaign['id'], $subject['id']); // keeps expiry current without waiting for cron
                $e = Repository::enrollment($e['id']);
            }
            $sales = Repository::sales($campaign['id'], null, $subject['id']);
            return rest_ensure_response($base + [
                'view'       => 'advisor',
                'advisor'    => $this->public_profile($subject),
                'enrollment' => $e ? [
                    'enroll_date' => $e['enroll_date'], 'window_end_date' => $e['window_end_date'], 'status' => $e['status'],
                    'welcome_package_status' => $e['welcome_package_status'], 'orientation_completed' => $e['orientation_completed'],
                    'days_left' => max(0, Util::days_between($today, $e['window_end_date'])),
                ] : null,
                'rules' => $engine->advisor_lines($campaign['id'], $subject['id']),
                'units' => count(RewardEngine::counted_sales($e, $sales)),
                'sales' => array_map(static fn($s) => [
                    'id' => $s['id'], 'invoice_date' => $s['invoice_date'], 'invoice_no' => $s['invoice_no'],
                    'serial_no' => $s['serial_no'], 'status' => $s['status'], 'counted' => RewardEngine::counts($e, $s),
                ], $sales),
                'awards' => array_map([$this, 'award_public'], Repository::awards($campaign['id'], null, $subject['id'], 'earned')),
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
        foreach (Repository::advisors_of($studio['id']) as $a) {
            $e     = $enrollments[$a['id']] ?? null;
            $count = count(RewardEngine::counted_sales($e, $sales[$a['id']] ?? []));
            $units += $count;
            $rows[] = [
                'id' => $a['id'], 'name' => $a['full_name'], 'code' => $a['advisor_code'], 'active' => $a['status'] === 'active',
                'enrolled' => (bool) $e, 'enroll_date' => $e['enroll_date'] ?? null, 'window_end_date' => $e['window_end_date'] ?? null,
                'days_left' => $e ? max(0, Util::days_between($today, $e['window_end_date'])) : null,
                'status' => $e['status'] ?? null, 'welcome_package_status' => $e['welcome_package_status'] ?? null,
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
        $campaign = $this->campaign();
        if (is_wp_error($campaign)) {
            return $campaign;
        }
        $status = (string) $r->get_param('status');
        $status = in_array($status, ['earned', 'cancelled'], true) ? $status : null;
        return rest_ensure_response(array_map([$this, 'award_public'], Repository::awards($campaign['id'], null, null, $status)));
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
