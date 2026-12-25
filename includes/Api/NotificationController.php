<?php
namespace Vorwerk\Portal\Api;

use Vorwerk\Portal\Data\Audit;
use Vorwerk\Portal\Notify\Feed;
use Vorwerk\Portal\Notify\Notifier;

/**
 * The portal's notification feed (everyone, scoped to what they may see) and the
 * email template settings (read: Admin / Sale Admin; change and test: Admin).
 */
final class NotificationController extends BaseController
{
    public function register(): void
    {
        $this->route('/notifications', 'GET', [$this, 'index'], [$this, 'can_view']);
        $this->route('/notifications/read', 'POST', [$this, 'read'], [$this, 'can_view']);
        $this->route('/admin/notify', 'GET', [$this, 'show_settings'], [$this, 'can_view_all']);
        $this->route('/admin/notify', 'PUT', [$this, 'save_settings'], [$this, 'can_manage']);
        $this->route('/admin/notify/test', 'POST', [$this, 'test'], [$this, 'can_manage']);
    }

    private function scope(): ?array
    {
        return Feed::scope($this->sees_all(), $this->profile());
    }

    public function index(\WP_REST_Request $r)
    {
        $scope = $this->scope();
        if (!$scope) {
            return $this->auth_error();
        }
        $user = get_current_user_id();
        if ($r->get_param('count_only')) {
            return rest_ensure_response(['unread' => Feed::unread($scope, $user)]);
        }
        $per   = min(50, max(5, (int) ($r->get_param('per_page') ?: 20)));
        $page  = max(1, (int) $r->get_param('page'));
        $res   = Feed::page($scope, $user, $page, $per);
        $staff = $this->sees_all();
        $res['items'] = array_map(static function (array $n) use ($staff): array {
            $out = [
                'id' => (int) $n['id'], 'event' => $n['event'], 'title' => $n['title'], 'body' => $n['body'],
                'created_at' => $n['created_at'], 'read' => $n['read_at'] !== null,
            ];
            if ($staff) { // who was emailed is staff information
                $out['email_status'] = $n['email_status'];
                $out['email_to']     = (string) $n['email_to'];
            }
            return $out;
        }, $res['items']);
        return rest_ensure_response($res + ['per_page' => $per]);
    }

    /** Body: {"ids":[1,2]} or {"all":true}. Read state is per person and changes no business data. */
    public function read(\WP_REST_Request $r)
    {
        $scope = $this->scope();
        if (!$scope) {
            return $this->auth_error();
        }
        $user = get_current_user_id();
        Feed::mark_read($scope, $user, $r->get_param('all') ? null : (array) $r->get_param('ids'));
        return rest_ensure_response(['unread' => Feed::unread($scope, $user)]);
    }

    // ---------------------------------------------------------------- settings

    public function show_settings()
    {
        return rest_ensure_response([
            'settings'     => Notifier::settings(),
            'placeholders' => Notifier::placeholders(),
            'can_edit'     => $this->is_admin(),
        ]);
    }

    public function save_settings(\WP_REST_Request $r)
    {
        [$clean, $errors] = Notifier::sanitize($r->get_param('settings'));
        if ($errors) {
            return $this->invalid($errors);
        }
        $old = Notifier::settings();
        update_option(Notifier::OPTION, $clean, false);
        Audit::log('notify.settings', 'wp_options', 0, $old, $clean, null, $this->reason($r));
        return $this->show_settings();
    }

    public function test(\WP_REST_Request $r)
    {
        $event = (string) $r->get_param('event');
        if (!in_array($event, Notifier::EVENTS, true)) {
            return $this->invalid(['Unknown notification.']);
        }
        // The template as typed (it may not be saved yet); only its own problems count here.
        [$clean, $errors] = Notifier::sanitize([$event => ['email' => true] + (array) $r->get_param('template')]);
        $cfg   = $clean[$event];
        $to    = Notifier::parse_recipients($cfg['recipients']);
        $label = Notifier::LABELS[$event] . ':';
        $own   = array_filter($errors, static fn($e) => strpos($e, $label) === 0 && strpos($e, 'switch the email off') === false);
        if (!$to && Notifier::people($cfg['recipients'])) {
            $to = array_filter([(string) wp_get_current_user()->user_email]); // a test never goes to a real Studio or Advisor
        }
        if (!$to) {
            $own[] = 'Add at least one recipient.';
        }
        if ($own) {
            return $this->invalid(array_values($own));
        }
        if (!Notifier::test($event, $cfg, $to)) {
            return $this->error('vw_mail', 'The email could not be sent. Check the mail settings (WP Mail SMTP).', 500);
        }
        return rest_ensure_response(['ok' => true, 'sent_to' => $to]);
    }
}
