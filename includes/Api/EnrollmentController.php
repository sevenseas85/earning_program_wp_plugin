<?php
namespace Vorwerk\Portal\Api;

use Vorwerk\Portal\Data\Audit;
use Vorwerk\Portal\Data\Repository;
use Vorwerk\Portal\Engine\RewardEngine;
use Vorwerk\Portal\Notify\Notifier;
use Vorwerk\Portal\Support\PrivateFiles;
use Vorwerk\Portal\Support\Util;

/** Enrollment (spec §5). Studio Owners create and read; only Admin changes anything. */
final class EnrollmentController extends BaseController
{
    private const VN_MOBILE = '/^(0|\+84)(3|5|7|8|9)\d{8}$/';

    public function register(): void
    {
        $this->route('/enrollments', 'GET', [$this, 'index'], [$this, 'can_view']);
        $this->route('/enrollments', 'POST', [$this, 'create'], [$this, 'can_create']);
        $this->route('/enrollments/(?P<id>\d+)', 'GET', [$this, 'show'], [$this, 'can_view_one']);
        $this->route('/enrollments/available', 'GET', [$this, 'available'], [$this, 'can_create']);
        $this->route('/enrollments/(?P<id>\d+)', 'PATCH', [$this, 'update'], [$this, 'can_manage']);
        $this->route('/enrollments/(?P<id>\d+)/attachments', 'POST', [$this, 'add_files'], [$this, 'can_manage']);
        $this->route('/enrollments/(?P<id>\d+)/attachments/(?P<aid>\d+)', 'GET', [$this, 'download'], [$this, 'can_download']);
        $this->route('/enrollments/(?P<id>\d+)/attachments/(?P<aid>\d+)', 'DELETE', [$this, 'remove_file'], [$this, 'can_manage']);
    }

    public function can_view_one(\WP_REST_Request $r)
    {
        if ($this->sees_all()) {
            return true;
        }
        $e = Repository::enrollment((int) $r['id']);
        return ($e && $this->may_view($e['studio_id'], $e['advisor_id'])) ? true : $this->auth_error();
    }

    /** Contracts: Admin / Sale Admin, or the Studio Owner of that studio. Never the Advisor. */
    public function can_download(\WP_REST_Request $r)
    {
        if ($this->sees_all()) {
            return true;
        }
        $me = $this->owner();
        $e  = Repository::enrollment((int) $r['id']);
        return ($me && $e && $e['studio_id'] === $me['id']) ? true : $this->auth_error();
    }

    // -------------------------------------------------------------------- read

    private function present(array $e, bool $files): array
    {
        return $this->present_all([$e], $files)[0];
    }

    /** Everything the rows need is loaded once per list, not once per row. */
    private function present_all(array $rows, bool $files): array
    {
        $people   = Repository::profiles_by_id(array_merge(array_column($rows, 'advisor_id'), array_column($rows, 'studio_id')));
        $attached = $files ? Repository::enrollment_attachments(array_column($rows, 'id')) : [];
        $programs = [];
        foreach (array_unique(array_column($rows, 'campaign_id')) as $id) {
            $programs[$id] = [
                'name'  => Repository::campaign($id)['campaign_name'] ?? '',
                'rules' => Repository::rules($id, false),
                'sales' => count($rows) === 1 ? [$rows[0]['advisor_id'] => Repository::sales($id, null, $rows[0]['advisor_id'])] : Repository::sales_by_advisor($id),
            ];
        }
        return array_map(function (array $e) use ($people, $attached, $programs, $files): array {
            $p       = $people[$e['advisor_id']] ?? null;
            $program = $programs[$e['campaign_id']];
            $out     = [
                'campaign_id' => $e['campaign_id'], 'campaign_name' => $program['name'],
                'id' => $e['id'], 'advisor_id' => $e['advisor_id'], 'studio_id' => $e['studio_id'],
                'studio_name' => $people[$e['studio_id']]['full_name'] ?? '',
                'advisor' => $p ? $this->public_profile($p) : null,
                'enroll_date' => $e['enroll_date'], 'contract_signed_date' => $e['contract_signed_date'], 'window_end_date' => $e['window_end_date'],
                'orientation_completed' => $e['orientation_completed'], 'welcome_package_status' => RewardEngine::welcome_status($e, $program['rules']),
                'status' => $e['status'], 'units' => count(RewardEngine::counted_sales($e, $program['sales'][$e['advisor_id']] ?? [])),
            ];
            if ($files) {
                $out['attachments'] = array_map(static fn($a) => [
                    'id' => $a['id'], 'name' => $a['original_name'], 'size' => $a['file_size'], 'mime' => $a['mime_type'],
                ], $attached[$e['id']] ?? []);
            }
            return $out;
        }, $rows);
    }

    public function index(\WP_REST_Request $r)
    {
        $campaign = $this->campaign($r);
        if (is_wp_error($campaign)) {
            return $campaign;
        }
        $studio  = null;
        $advisor = null;
        $files   = true;
        if ($this->sees_all()) {
            $studio = (int) $r->get_param('studio_id') ?: null;
        } else {
            $me = $this->profile();
            if ($me['role_type'] === 'vw_studio_owner') {
                $studio = $me['id'];
            } else {
                $advisor = $me['id'];
                $files   = false;
            }
        }
        // live=1: whoever can take a sale now, across all programs.
        $rows = $r->get_param('live') && !$advisor
            ? Repository::live_enrollments($studio)
            : Repository::enrollments($campaign['id'], $studio, $advisor);
        return rest_ensure_response($this->present_all($rows, $files));
    }

    public function show(\WP_REST_Request $r)
    {
        $e = Repository::enrollment((int) $r['id']);
        if (!$e) {
            return $this->error('vw_not_found', 'Enrollment not found.', 404);
        }
        $me = $this->profile();
        return rest_ensure_response($this->present($e, $this->sees_all() || ($me && $me['role_type'] === 'vw_studio_owner')));
    }

    // ------------------------------------------------------------------ create

    /** Existing active Advisors of a studio who are not yet in this program (they may be in other programs). */
    public function available(\WP_REST_Request $r)
    {
        $campaign = $this->campaign($r);
        if (is_wp_error($campaign)) {
            return $campaign;
        }
        if (!$this->is_admin() && self::closed($campaign, Util::today())) {
            return rest_ensure_response([]);
        }
        $studioId = $this->is_admin() ? (int) $r->get_param('studio_id') : $this->owner()['id'];
        // Admin may omit the studio to list everyone; a Studio Owner always has its own id here.
        $advisors = $studioId ? Repository::advisors_of($studioId) : Repository::profiles(['role_type' => 'vw_advisor']);
        $enrolled = Repository::enrollments_by_advisor($campaign['id']);
        $rows     = array_filter($advisors, static fn($a) => $a['status'] === 'active' && !isset($enrolled[$a['id']]));
        return rest_ensure_response(array_values(array_map([$this, 'public_profile'], $rows)));
    }

    /** True once today is past the program's enrollment expiry date (only for programs with a strict period). */
    private static function closed(array $campaign, string $today): bool
    {
        return !empty($campaign['enroll_period_strict']) && !empty($campaign['enroll_close_date']) && $today > $campaign['enroll_close_date'];
    }

    public function create(\WP_REST_Request $r)
    {
        if (PrivateFiles::body_too_large()) {
            return $this->error('vw_too_large', sprintf(__('The upload is larger than the server accepts (%s). Attach smaller files.', 'vorwerk-earning-portal'), ini_get('post_max_size')), 413);
        }
        $campaign = $this->campaign($r);
        if (is_wp_error($campaign)) {
            return $campaign;
        }
        $admin    = $this->is_admin();
        $reason   = $this->reason($r);
        $dryRun   = (bool) $r->get_param('dry_run');
        $today    = Util::today();
        $errors   = [];
        $warnings = [];
        $override = [];

        // Studio: a Studio Owner is always its own studio; Admin chooses one.
        $studio   = $admin ? Repository::profile((int) $r->get_param('studio_id')) : $this->owner();
        $existing = null;
        if ((int) $r->get_param('advisor_id')) {
            $existing = Repository::profile((int) $r->get_param('advisor_id'));
            if (!$existing || $existing['role_type'] !== 'vw_advisor' || (!$admin && $existing['parent_studio_id'] !== $studio['id'])) {
                return $this->error('vw_not_found', 'Advisor not found.', 404);
            }
            if ($admin) {
                $studio = Repository::profile((int) $existing['parent_studio_id']);
            } elseif ($existing['status'] !== 'active') {
                return $this->invalid([__('This Advisor is not active.', 'vorwerk-earning-portal')]);
            }
        }
        if (!$studio || $studio['role_type'] !== 'vw_studio_owner' || $studio['status'] !== 'active') {
            return $this->invalid([__('Choose an active Studio Owner.', 'vorwerk-earning-portal')]);
        }

        $d = [
            'first_name' => self::name_part($r->get_param('first_name') ?? ($existing['first_name'] ?? '')),
            'last_name'  => self::name_part($r->get_param('last_name') ?? ($existing['last_name'] ?? '')),
            'dob'        => Util::date($r->get_param('dob') ?? ($existing['dob'] ?? '')),
            'email'      => $existing ? (string) $existing['email'] : strtolower(sanitize_email((string) $r->get_param('email'))),
            'phone'      => self::phone($r->get_param('phone') ?? ($existing['phone'] ?? '')),
            'contract_signed_date' => Util::date($r->get_param('contract_signed_date')),
            'enroll_date'          => Util::date($r->get_param('enroll_date')),
        ];
        // A Studio Owner cannot edit an existing profile, only fill in what is still missing.
        if ($existing && !$admin) {
            foreach (['first_name', 'last_name', 'dob', 'phone'] as $key) {
                $d[$key] = $existing[$key] ?: $d[$key];
            }
        }

        foreach (['first_name' => __('First name', 'vorwerk-earning-portal'), 'last_name' => __('Last name', 'vorwerk-earning-portal')] as $key => $label) {
            if ($d[$key] === '' || mb_strlen($d[$key]) > 80) {
                $errors[] = sprintf(__('%s is required (up to 80 characters).', 'vorwerk-earning-portal'), $label);
            }
        }
        if (!$d['dob'] || $d['dob'] >= $today) {
            $errors[] = __('Date of birth must be a valid date in the past.', 'vorwerk-earning-portal');
        }
        if (!is_email($d['email'])) {
            $errors[] = __('A valid email address is required.', 'vorwerk-earning-portal');
        } elseif (!$existing && (email_exists($d['email']) || username_exists($d['email']) || Repository::email_in_use($d['email']))) {
            $errors[] = __('This email address is already registered.', 'vorwerk-earning-portal');
        }
        if (!preg_match(self::VN_MOBILE, $d['phone'])) {
            $errors[] = __('Phone must be a Vietnamese mobile number (for example 0912345678).', 'vorwerk-earning-portal');
        } elseif (Repository::phone_in_use($d['phone'], $existing['id'] ?? 0)) {
            $warnings[] = __('Another profile already uses this phone number.', 'vorwerk-earning-portal');
        }
        if (!$d['contract_signed_date'] || $d['contract_signed_date'] > $today) {
            $errors[] = __('Contract signing date is required and cannot be in the future.', 'vorwerk-earning-portal');
        }
        // No enrollment period, but never a future date (decided 2026-11-27). Not overridable.
        if (!$d['enroll_date'] || $d['enroll_date'] > $today) {
            $errors[] = __('Enroll date is required and cannot be in the future.', 'vorwerk-earning-portal');
        }
        // Programs with a strict enrollment period (February 2027) accept only dates inside it. Not overridable.
        if ($campaign['enroll_period_strict'] && $d['enroll_date']
            && ($d['enroll_date'] < $campaign['enroll_open_date'] || $d['enroll_date'] > $campaign['enroll_close_date'])) {
            $errors[] = sprintf(
                __('Enroll date for this program must be between %1$s and %2$s.', 'vorwerk-earning-portal'),
                Util::human_date($campaign['enroll_open_date']), Util::human_date($campaign['enroll_close_date'])
            );
        }
        // Enrollment expiry (set by Admin under Campaign): after the close date a Studio Owner cannot enroll at all,
        // whatever enroll date is typed. Admin is exempt.
        if (!$admin && self::closed($campaign, $today)) {
            $errors[] = sprintf(__('Enrollment for this program closed on %s.', 'vorwerk-earning-portal'), Util::human_date($campaign['enroll_close_date']));
        }
        // Studio Owners may back-date the enroll date by a few days only (Admin is not limited).
        if (!$admin && $campaign['enroll_backdate_days'] !== null && $d['enroll_date']
            && $d['enroll_date'] < Util::add_days($today, -(int) $campaign['enroll_backdate_days'])) {
            $errors[] = sprintf(__('Enroll date can only be chosen within the last %s days.', 'vorwerk-earning-portal'), (int) $campaign['enroll_backdate_days']);
        }
        if ($campaign['status'] === 'draft') {
            $errors[] = __('The campaign is not open for enrollment.', 'vorwerk-earning-portal');
        } elseif ($campaign['status'] !== 'active') {
            $override[] = __('The campaign is not open for enrollment.', 'vorwerk-earning-portal');
        }
        // Each program is separate: an Advisor may be in several at once, but only once in the same program.
        if ($existing && Repository::enrollment_for($campaign['id'], $existing['id'])) {
            $errors[] = __('This Advisor is already enrolled in the campaign.', 'vorwerk-earning-portal');
        }
        if ($override && !($admin && $reason !== '')) {
            $errors = array_merge($errors, $override, $admin ? [__('Give a reason to override.', 'vorwerk-earning-portal')] : []);
        }

        $files = PrivateFiles::normalise($_FILES['attachments'] ?? null);
        if (!$files) {
            $errors[] = __('Attach at least one contract file (PDF, JPG or PNG).', 'vorwerk-earning-portal');
        }
        $errors = array_merge($errors, PrivateFiles::validate($files));

        if ($errors) {
            return $this->invalid($errors);
        }
        $windowEnd = RewardEngine::window_end($campaign, Repository::rules($campaign['id']), $d['enroll_date']);
        if ($dryRun) {
            return rest_ensure_response(['ok' => true, 'warnings' => $warnings, 'window_end_date' => $windowEnd, 'window_days' => Util::days_between($d['enroll_date'], $windowEnd)]);
        }

        // One transaction: user, profile, enrollment, attachments, audit.
        $stored    = [];
        $newUserId = 0;
        Repository::begin();
        $fail = function (\WP_Error $error) use (&$stored, &$newUserId) {
            Repository::rollback();
            array_map([PrivateFiles::class, 'remove'], $stored);
            if ($newUserId) {
                $this->delete_wp_user($newUserId);
            }
            return $error;
        };

        $now = Util::now();
        if ($existing) {
            $advisorId = $existing['id'];
            Repository::lock_profile($advisorId);
            $full      = self::full_name($d['first_name'], $d['last_name']);
            Repository::update('profiles', [
                'first_name' => $d['first_name'], 'last_name' => $d['last_name'], 'full_name' => $full, 'dob' => $d['dob'],
                'phone' => $d['phone'], 'updated_at' => $now,
            ], ['id' => $advisorId]);
            wp_update_user(['ID' => $existing['wp_user_id'], 'first_name' => $d['first_name'], 'last_name' => $d['last_name'], 'display_name' => $full]);
        } else {
            $advisorId = $this->create_member([
                'email' => $d['email'], 'first_name' => $d['first_name'], 'last_name' => $d['last_name'], 'phone' => $d['phone'],
                'dob' => $d['dob'], 'role_type' => 'vw_advisor', 'parent' => $studio['id'], 'join_date' => $d['enroll_date'],
            ]);
            if (is_wp_error($advisorId)) {
                return $fail($advisorId);
            }
            $newUserId = (int) Repository::profile($advisorId)['wp_user_id'];
        }

        $enrollmentId = Repository::insert('campaign_enrollments', [
            'campaign_id' => $campaign['id'], 'advisor_id' => $advisorId, 'studio_id' => $studio['id'],
            'program_option' => 'option_a_december', 'enroll_date' => $d['enroll_date'], 'contract_signed_date' => $d['contract_signed_date'],
            'window_end_date' => $windowEnd, 'submitted_by' => get_current_user_id(), 'created_at' => $now, 'updated_at' => $now,
        ]);
        if (!$enrollmentId) {
            return $fail($this->error('vw_duplicate', __('This Advisor is already enrolled in the campaign.', 'vorwerk-earning-portal'), 409));
        }
        if (!$this->save_files($enrollmentId, $files, $stored)) {
            return $fail($this->error('vw_files', __('The attachments could not be saved.', 'vorwerk-earning-portal'), 500));
        }
        Audit::log('enrollment.create', 'vw_campaign_enrollments', $enrollmentId, null,
            $d + ['campaign_id' => $campaign['id'], 'advisor_id' => $advisorId, 'studio_id' => $studio['id'], 'files' => count($files)], null, $reason);
        Repository::commit();

        if ($newUserId) {
            wp_new_user_notification($newUserId, null, 'user'); // "set your password" link
        }
        // Feed entry + email (Vorwerk Earning -> Notifications), in the site language.
        Notifier::enrollment($enrollmentId);
        (new RewardEngine())->sync_advisor($campaign['id'], $advisorId);

        return rest_ensure_response($this->present(Repository::enrollment($enrollmentId), true) + ['warnings' => $warnings]);
    }

    private function save_files(int $enrollmentId, array $files, array &$stored): bool
    {
        foreach ($files as $file) {
            $row = PrivateFiles::store($file);
            if (!$row) {
                return false;
            }
            $stored[] = $row['stored_path'];
            if (!Repository::insert('enrollment_attachments', $row + [
                'enrollment_id' => $enrollmentId, 'uploaded_by' => get_current_user_id(), 'created_at' => Util::now(),
            ])) {
                return false;
            }
        }
        return true;
    }

    // ------------------------------------------------------------------ admin

    public function update(\WP_REST_Request $r)
    {
        $e = Repository::enrollment((int) $r['id']);
        if (!$e) {
            return $this->error('vw_not_found', 'Enrollment not found.', 404);
        }
        $reason = $this->reason($r);
        if ($reason === '') {
            return $this->invalid(['A reason is required for every change.']);
        }
        $errors = [];
        $data   = [];
        foreach (['enroll_date', 'contract_signed_date'] as $key) {
            if ($r->has_param($key)) {
                $date = Util::date($r->get_param($key));
                // A saved future enroll date (from before the rule) may stay unchanged.
                if (!$date || ($date > Util::today() && ($key === 'contract_signed_date' || $date !== $e[$key]))) {
                    $errors[] = str_replace('_', ' ', ucfirst($key)) . ' must be a valid date, not in the future.';
                } elseif ($date !== $e[$key]) {
                    $data[$key] = $date;
                }
            }
        }
        if ($r->has_param('status')) {
            $state = (string) $r->get_param('status');
            if (!in_array($state, ['active', 'inactive'], true)) {
                $errors[] = 'Invalid enrollment status.';
            } elseif ($state === 'inactive' && $e['status'] !== 'inactive') {
                $data['status'] = 'inactive';
            } elseif ($state === 'active' && $e['status'] === 'inactive') {
                $advisor = Repository::profile($e['advisor_id']);
                if (!$advisor || $advisor['parent_studio_id'] !== $e['studio_id']) {
                    $errors[] = 'This Advisor has since moved to another studio, so the old enrollment cannot be reactivated.';
                } else {
                    $data['status'] = 'active';
                }
            }
        }
        $campaign = Repository::campaign($e['campaign_id']);
        if (isset($data['enroll_date']) && $campaign['enroll_period_strict']
            && ($data['enroll_date'] < $campaign['enroll_open_date'] || $data['enroll_date'] > $campaign['enroll_close_date'])) {
            $errors[] = 'Enroll date must be inside the program enrollment period.';
        }
        if ($r->has_param('orientation_completed')) {
            $data['orientation_completed'] = (int) (bool) $r->get_param('orientation_completed');
        }
        if ($r->has_param('welcome_package_status')) {
            $status = (string) $r->get_param('welcome_package_status');
            if (!in_array($status, ['pending', 'sent'], true)) {
                $errors[] = 'Invalid Welcome Package status.';
            }
            $data['welcome_package_status'] = $status;
        }
        if (($data['welcome_package_status'] ?? '') === 'sent' && $e['welcome_package_status'] !== 'sent'
            && RewardEngine::welcome_status(array_merge($e, array_intersect_key($data, ['enroll_date' => 1])), Repository::rules($e['campaign_id'], false)) === 'not_eligible') {
            $errors[] = 'This enroll date is not eligible for the Welcome Package.';
        }
        if ($errors) {
            return $this->invalid($errors);
        }
        if (isset($data['enroll_date'])) {
            $data['window_end_date'] = RewardEngine::window_end($campaign, Repository::rules($e['campaign_id']), $data['enroll_date']);
        }
        if ($data) {
            if (($data['status'] ?? '') === 'inactive') {
                (new RewardEngine())->sync_advisor($e['campaign_id'], $e['advisor_id']); // settle what is earned before freezing
            }
            Repository::update('campaign_enrollments', $data + ['updated_at' => Util::now()], ['id' => $e['id']]);
            Audit::log('enrollment.update', 'vw_campaign_enrollments', $e['id'], array_intersect_key($e, $data), $data, null, $reason);
            (new RewardEngine())->sync_advisor($e['campaign_id'], $e['advisor_id']);
            if (isset($data['welcome_package_status']) && $data['welcome_package_status'] !== $e['welcome_package_status']) {
                Repository::sync_welcome_delivery($e['campaign_id'], $e['advisor_id'], $data['welcome_package_status'] === 'sent');
            }
        }
        return rest_ensure_response($this->present(Repository::enrollment($e['id']), true));
    }

    public function add_files(\WP_REST_Request $r)
    {
        if (PrivateFiles::body_too_large()) {
            return $this->error('vw_too_large', 'The upload is larger than the server accepts.', 413);
        }
        $e      = Repository::enrollment((int) $r['id']);
        $reason = $this->reason($r);
        if (!$e) {
            return $this->error('vw_not_found', 'Enrollment not found.', 404);
        }
        $files  = PrivateFiles::normalise($_FILES['attachments'] ?? null);
        $errors = PrivateFiles::validate($files);
        if ($reason === '') {
            $errors[] = 'A reason is required for every change.';
        }
        if (!$files) {
            $errors[] = 'Choose a file.';
        } elseif (count($files) + count(Repository::attachments($e['id'])) > PrivateFiles::MAX_FILES) {
            $errors[] = 'An enrollment holds at most ' . PrivateFiles::MAX_FILES . ' files.';
        }
        if ($errors) {
            return $this->invalid($errors);
        }
        $stored = [];
        if (!$this->save_files($e['id'], $files, $stored)) {
            return $this->error('vw_files', __('The attachments could not be saved.', 'vorwerk-earning-portal'), 500);
        }
        Audit::log('attachment.add', 'vw_enrollment_attachments', $e['id'], null, ['files' => count($files)], null, $reason);
        return rest_ensure_response($this->present($e, true));
    }

    private function attachment_of(\WP_REST_Request $r): ?array
    {
        $a = Repository::attachment((int) $r['aid']);
        return ($a && $a['enrollment_id'] === (int) $r['id']) ? $a : null;
    }

    public function download(\WP_REST_Request $r)
    {
        $a = $this->attachment_of($r);
        if (!$a || !PrivateFiles::send($a)) {
            return $this->error('vw_not_found', 'File not found.', 404);
        }
    }

    public function remove_file(\WP_REST_Request $r)
    {
        $a      = $this->attachment_of($r);
        $reason = $this->reason($r);
        if (!$a) {
            return $this->error('vw_not_found', 'File not found.', 404);
        }
        if ($reason === '') {
            return $this->invalid(['A reason is required for every change.']);
        }
        Repository::delete('enrollment_attachments', ['id' => $a['id']]);
        PrivateFiles::remove($a['stored_path']);
        Audit::log('attachment.delete', 'vw_enrollment_attachments', $a['id'], ['name' => $a['original_name'], 'sha256' => $a['sha256']], null, null, $reason);
        return rest_ensure_response(['ok' => true]);
    }
}
