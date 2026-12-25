<?php
defined('ABSPATH') || exit;
?>
<div class="wrap vw-notify" x-data="vwNotifications" x-cloak>
  <h1 class="wp-heading-inline">Notifications</h1>
  <hr class="wp-header-end">
  <?php if ($readonly) : ?><div class="notice notice-info inline"><p>Read-only access: you can view the email templates, but not change them.</p></div><?php endif; ?>
  <div class="vw-ok" x-show="msg" x-text="msg"></div>
  <div class="vw-errs" x-show="err" x-text="err"></div>

  <p class="description">Every new enrollment and every reward earned appears in the portal's notification list
    (Studio Owners see their studio, Advisors their own, Admins and Sale Admins everything).
    Here you choose whether an email also goes out, to whom, and what it says. Emails are sent in the site language.</p>

  <template x-if="settings">
    <form @submit.prevent="save()">
      <fieldset class="vw-fs" :disabled="ro">
        <template x-for="ev in events" :key="ev.key">
          <div class="vw-card">
            <h2 x-text="ev.label"></h2>
            <p><label><input type="checkbox" x-model="settings[ev.key].email"> Send an email</label></p>
            <div class="vw-grid">
              <label>Send to <small>(one per line, up to 20 addresses)</small>
                <textarea rows="3" x-model="settings[ev.key].recipients" :required="settings[ev.key].email"></textarea>
              </label>
              <div class="vw-wide">
                <p x-show="!ro">
                  <button type="button" class="button" :disabled="sendsTo(ev.key, '{studio_email}')" @click="addPerson(ev.key, '{studio_email}')">+ {studio_email}</button>
                  <button type="button" class="button" :disabled="sendsTo(ev.key, '{advisor_email}')" @click="addPerson(ev.key, '{advisor_email}')">+ {advisor_email}</button>
                </p>
                <p class="description"><code>{studio_email}</code> sends to the Advisor’s own Studio, <code>{advisor_email}</code> to that Advisor. Other Studios and Advisors get nothing. Everyone gets a separate email.</p>
                <p class="description" x-show="(sendsTo(ev.key, '{studio_email}') || sendsTo(ev.key, '{advisor_email}')) && settings[ev.key].body.includes('{admin_url}')">The message contains <code>{admin_url}</code>, which Studios and Advisors cannot open. Use <code>{portal_url}</code> for a link that works for them.</p>
              </div>
              <label class="vw-wide">Subject<input type="text" x-model="settings[ev.key].subject" maxlength="200" required></label>
              <label class="vw-wide">Message <small>(plain text)</small>
                <textarea rows="8" x-model="settings[ev.key].body" maxlength="5000" required></textarea>
              </label>
            </div>
            <p class="vw-ph"><strong>Placeholders</strong> <small>(click to copy)</small><br>
              <template x-for="(label, code) in placeholders[ev.key]" :key="code">
                <code :title="label" @click="copy(code)" x-text="code"></code>
              </template>
            </p>
            <p x-show="!ro"><button type="button" class="button" @click="test(ev.key)" :disabled="busy">Send test email</button>
              <span class="description">Uses the text above (even unsaved) with sample values, sent to the fixed addresses above, or to you if there are none. Studios and Advisors never get test emails.</span></p>
          </div>
        </template>
        <p x-show="!ro"><button class="button button-primary" :disabled="busy">Save notification settings</button></p>
      </fieldset>
    </form>
  </template>

  <div class="vw-card">
    <h2>Recent notifications</h2>
    <table class="widefat striped">
      <thead><tr><th>When</th><th>Event</th><th>Notification</th><th>Email</th></tr></thead>
      <tbody>
        <template x-for="n in log" :key="n.id">
          <tr>
            <td x-text="n.created_at"></td>
            <td x-text="labelOf(n.event)"></td>
            <td><strong x-text="n.title"></strong><br><span x-text="n.body"></span></td>
            <td>
              <span class="vw-badge" :class="n.email_status" x-text="n.email_status === 'off' ? 'not sent' : n.email_status"></span>
              <br><small x-text="n.email_to"></small>
            </td>
          </tr>
        </template>
        <tr x-show="!log.length"><td colspan="4">No notifications yet.</td></tr>
      </tbody>
    </table>
    <p>
      <button class="button" @click="go(page-1)" :disabled="page<=1">‹ Prev</button>
      <span x-text="' Page ' + page + ' of ' + pages + ' '"></span>
      <button class="button" @click="go(page+1)" :disabled="page>=pages">Next ›</button>
    </p>
  </div>
</div>
