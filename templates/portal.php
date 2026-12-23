<?php
/** Signed-in Earning dashboard (Studio Owner / Advisor). Sits inside the Alpine scope vwPortal. */
defined('ABSPATH') || exit;
?>
<section class="app" x-show="step==='app'">
  <div class="wrap">
    <div class="app-head">
      <div class="stack">
        <h2><?php esc_html_e('Earning dashboard', 'vorwerk-earning-portal'); ?></h2>
        <p class="muted" x-show="me && me.profile">
          <span x-text="me && me.profile && me.profile.name"></span> ·
          <span x-text="isOwner ? t('studio_owner') : t('advisor')"></span> ·
          <span x-text="me && me.profile && me.profile.advisor_code"></span>
        </p>
        <p class="muted" x-show="isStaff">
          <span x-text="me && me.name"></span> · <span x-text="isAdmin ? t('vorwerk_admin') : t('sale_admin')"></span> ·
          <a :href="cfg.adminUrl"><?php esc_html_e('Go to WordPress admin', 'vorwerk-earning-portal'); ?></a>
        </p>
        <p class="muted" x-show="campaign">
          <span x-text="campaign && campaign.name"></span> ·
          <span x-text="campaign && (d(campaign.start_date) + ' → ' + d(campaign.end_date))"></span>
        </p>
      </div>
      <div class="head-actions">
        <button type="button" class="bell" :class="unread && 'bell-on'" @click="openTab('notifications')" :aria-label="t('notifications_n', unread)">
          <svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path fill="currentColor" d="M12 22a2.5 2.5 0 0 0 2.45-2h-4.9A2.5 2.5 0 0 0 12 22Zm7-6V11a7 7 0 0 0-5.5-6.84V3.5a1.5 1.5 0 0 0-3 0v.66A7 7 0 0 0 5 11v5l-2 2v1h18v-1l-2-2Z"/></svg>
          <span class="bell-count" x-show="unread" x-text="unread > 99 ? '99+' : unread"></span>
        </button>
        <div class="account" @click.outside="menuOpen=false" @keydown.escape="menuOpen=false">
          <button type="button" class="bell" :class="menuOpen && 'bell-on'" @click="menuOpen=!menuOpen" aria-haspopup="menu" :aria-expanded="menuOpen ? 'true' : 'false'" aria-label="<?php esc_attr_e('Account', 'vorwerk-earning-portal'); ?>">
            <svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path fill="currentColor" d="M12 12a4.5 4.5 0 1 0 0-9 4.5 4.5 0 0 0 0 9Zm0 2c-3.6 0-8 1.8-8 5v2h16v-2c0-3.2-4.4-5-8-5Z"/></svg>
          </button>
          <div class="account-menu" role="menu" x-show="menuOpen" x-cloak>
            <button type="button" role="menuitem" @click="openTab('profile')"><?php esc_html_e('My profile', 'vorwerk-earning-portal'); ?></button>
            <button type="button" role="menuitem" @click="openTab('password')"><?php esc_html_e('Change password', 'vorwerk-earning-portal'); ?></button>
            <button type="button" role="menuitem" @click="logout"><?php esc_html_e('Sign out', 'vorwerk-earning-portal'); ?></button>
          </div>
        </div>
      </div>
    </div>

    <p class="msg-error" x-show="error" x-text="error" role="alert"></p>
    <p class="msg-ok" x-show="done" x-text="done" role="status"></p>

    <div class="controls" x-show="isStaff">
      <label class="field">Studio
        <select class="input" x-model="studioId" @change="changeStudio" :disabled="busy">
          <option value="">— <?php esc_html_e('choose a Studio', 'vorwerk-earning-portal'); ?> —</option>
          <template x-for="s in (me && me.studios) || []" :key="s.id"><option :value="s.id" x-text="s.name + ' · ' + s.code"></option></template>
        </select>
      </label>
    </div>
    <p class="notice" x-show="isStaff && !studioId && tab==='dashboard' && me && me.studios.length"><?php esc_html_e('Choose a Studio to start.', 'vorwerk-earning-portal'); ?></p>
    <p class="notice" x-show="isAdmin && me && !me.studios.length"><?php esc_html_e('There are no Studio Owners yet. Add one in wp-admin.', 'vorwerk-earning-portal'); ?></p>

    <div class="tabs">
      <button type="button" class="tab" :class="tab==='dashboard' && 'tab-on'" @click="openTab('dashboard')"><?php esc_html_e('Dashboard', 'vorwerk-earning-portal'); ?></button>
      <button type="button" class="tab" x-show="canWrite" :class="tab==='enroll' && 'tab-on'" @click="openTab('enroll')"><?php esc_html_e('Enroll Advisor', 'vorwerk-earning-portal'); ?></button>
      <button type="button" class="tab" x-show="canWrite" :class="tab==='sale' && 'tab-on'" @click="openTab('sale')"><?php esc_html_e('Add sales', 'vorwerk-earning-portal'); ?></button>
      <button type="button" class="tab" x-show="canRead" :class="tab==='records' && 'tab-on'" @click="openTab('records')"><?php esc_html_e('Records', 'vorwerk-earning-portal'); ?></button>
      <button type="button" class="tab" :class="tab==='info' && 'tab-on'" @click="openTab('info')"><?php esc_html_e('Program rules', 'vorwerk-earning-portal'); ?></button>
      <button type="button" class="tab" :class="tab==='notifications' && 'tab-on'" @click="openTab('notifications')">
        <?php esc_html_e('Notifications', 'vorwerk-earning-portal'); ?><span class="tab-count" x-show="unread" x-text="unread > 99 ? '99+' : unread"></span>
      </button>
    </div>

    <div class="controls" x-show="campaigns.length > 1 && ['dashboard','records','info'].includes(tab)">
      <label class="field"><?php esc_html_e('Program', 'vorwerk-earning-portal'); ?>
        <select class="input" x-model="campaignId" @change="changeProgram()" :disabled="busy">
          <template x-for="c in campaigns" :key="c.id"><option :value="String(c.id)" :selected="String(c.id)===campaignId" x-text="c.name"></option></template>
        </select>
      </label>
    </div>

    <div class="controls" x-show="canRead && tab==='dashboard'">
      <label class="field"><?php esc_html_e('View as', 'vorwerk-earning-portal'); ?>
        <select class="input" x-model="viewerId" @change="loadDashboard()">
          <option value="" x-text="isStaff ? t('studio_overview') : t('my_overview')"></option>
          <template x-for="a in team" :key="a.id"><option :value="a.id" x-text="a.name + ' · ' + a.code"></option></template>
        </select>
      </label>
      <span class="muted" x-show="busy"><?php esc_html_e('Loading…', 'vorwerk-earning-portal'); ?></span>
    </div>

    <!-- ===================== program rules (edited in wp-admin: Program pages) ===================== -->
    <div x-show="tab==='info'">
      <?php $vw_pages = \Vorwerk\Portal\Portal\ProgramPage::published(); ?>
      <?php foreach (\Vorwerk\Portal\Data\Repository::open_campaigns() as $vw_program) : ?>
        <section class="card" x-show="campaignId==='<?php echo (int) $vw_program['id']; ?>'">
          <h2><?php echo esc_html($vw_program['campaign_name']); ?></h2>
          <?php if (!empty($vw_pages[$vw_program['id']])) : ?>
            <div class="vw-info" x-ignore><?php echo $vw_pages[$vw_program['id']]; // phpcs:ignore -- editor content, already filtered ?></div>
          <?php else : ?>
            <p class="muted"><?php esc_html_e('The rules of this program have not been published yet.', 'vorwerk-earning-portal'); ?></p>
          <?php endif; ?>
        </section>
      <?php endforeach; ?>
    </div>

    <!-- ===================== one Advisor ===================== -->
    <template x-if="tab==='dashboard' && dashView==='advisor'">
      <div class="stack">
        <div class="card" x-show="!dash.enrollment">
          <p><strong x-text="dash.advisor.name"></strong> <?php esc_html_e('is not enrolled in this program yet.', 'vorwerk-earning-portal'); ?></p>
        </div>

        <template x-if="dash.enrollment">
          <div class="stack">
            <p class="notice" x-show="dash.enrollment.status==='inactive'"><?php esc_html_e('This enrollment is inactive. Nothing new can be earned in it.', 'vorwerk-earning-portal'); ?></p>
            <div class="kpis">
              <div class="kpi"><p class="kpi-label"><?php esc_html_e('TM7 sold in window', 'vorwerk-earning-portal'); ?></p><p class="kpi-value kpi-brand" x-text="dash.units"></p><p class="muted" x-text="dash.campaign.name"></p></div>
              <div class="kpi"><p class="kpi-label"><?php esc_html_e('Days left', 'vorwerk-earning-portal'); ?></p><p class="kpi-value" x-text="dash.enrollment.days_left"></p></div>
              <div class="kpi"><p class="kpi-label"><?php esc_html_e('Window ends', 'vorwerk-earning-portal'); ?></p><p class="kpi-value" x-text="d(dash.enrollment.window_end_date)"></p></div>
              <div class="kpi"><p class="kpi-label"><?php esc_html_e('Welcome Package', 'vorwerk-earning-portal'); ?></p><p class="kpi-value" x-text="t('package_' + dash.enrollment.welcome_package_status)"></p></div>
            </div>

            <template x-for="l in dash.rules.filter(l => l.category==='tm7_device')" :key="l.rule_id">
              <div class="card">
                <div class="card-head">
                  <h3 x-text="l.label"></h3>
                  <span class="badge" :class="!l.achieved && 'badge-off'" x-text="ruleStatus(l)"></span>
                </div>
                <div class="bar"><div class="bar-fill" :style="'width:' + Math.min(100, Math.floor(l.progress * 100 / l.threshold)) + '%'"></div></div>
                <p class="muted" x-text="t('progress_line', l.progress, l.threshold, d(l.window_start || dash.enrollment.enroll_date), d(l.window_end))"></p>
                <p class="msg-ok" x-show="dash.awards.some(a => a.rule_id === l.rule_id)">
                  <strong><?php esc_html_e('Qualified for 1 TM7.', 'vorwerk-earning-portal'); ?></strong> <?php esc_html_e('Your Studio Owner provides the TM7.', 'vorwerk-earning-portal'); ?>
                </p>
              </div>
            </template>

            <div class="card" x-show="dash.rules.some(l => l.category==='milestone_gift')">
              <h3><?php esc_html_e('Milestone gifts', 'vorwerk-earning-portal'); ?></h3>
              <div class="table-wrap">
                <table class="table">
                  <thead><tr><th><?php esc_html_e('Milestone', 'vorwerk-earning-portal'); ?></th><th><?php esc_html_e('Gift', 'vorwerk-earning-portal'); ?></th><th><?php esc_html_e('Status', 'vorwerk-earning-portal'); ?></th></tr></thead>
                  <tbody>
                    <template x-for="l in dash.rules.filter(l => l.category==='milestone_gift')" :key="l.rule_id">
                      <tr><td x-text="l.label"></td><td x-text="l.reward_item_name"></td>
                          <td><span class="badge" :class="!l.achieved && 'badge-off'" x-text="ruleStatus(l)"></span></td></tr>
                    </template>
                  </tbody>
                </table>
              </div>
            </div>

            <div class="card">
              <h3><?php esc_html_e('Recorded sales', 'vorwerk-earning-portal'); ?></h3>
              <div class="table-wrap">
                <table class="table">
                  <thead><tr><th><?php esc_html_e('Invoice date', 'vorwerk-earning-portal'); ?></th><th><?php esc_html_e('Invoice number', 'vorwerk-earning-portal'); ?></th><th><?php esc_html_e('Serial number', 'vorwerk-earning-portal'); ?></th><th><?php esc_html_e('Status', 'vorwerk-earning-portal'); ?></th></tr></thead>
                  <tbody>
                    <template x-for="s in dash.sales" :key="s.id">
                      <tr><td x-text="d(s.invoice_date)"></td><td x-text="s.invoice_no"></td><td x-text="s.serial_no"></td>
                          <td><span class="badge" :class="!s.counted && 'badge-off'" x-text="saleState(s)"></span></td></tr>
                    </template>
                    <tr x-show="!dash.sales.length"><td colspan="4" class="muted"><?php esc_html_e('No sales recorded yet.', 'vorwerk-earning-portal'); ?></td></tr>
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        </template>
      </div>
    </template>

    <!-- ===================== studio overview ===================== -->
    <template x-if="tab==='dashboard' && dashView==='studio'">
      <div class="stack">
        <div class="kpis">
          <div class="kpi"><p class="kpi-label"><?php esc_html_e('Enrolled Advisors', 'vorwerk-earning-portal'); ?></p><p class="kpi-value" x-text="dash.kpis.enrolled"></p></div>
          <div class="kpi"><p class="kpi-label"><?php esc_html_e('TM7 sold', 'vorwerk-earning-portal'); ?></p><p class="kpi-value kpi-brand" x-text="dash.kpis.units"></p><p class="muted" x-text="dash.campaign.name"></p></div>
          <div class="kpi"><p class="kpi-label"><?php esc_html_e('Qualified Advisors', 'vorwerk-earning-portal'); ?></p><p class="kpi-value" x-text="dash.kpis.qualified"></p></div>
        </div>

        <template x-for="v in dash.vouchers" :key="v.rule_id">
          <div class="card">
            <div class="card-head">
              <h3 x-text="v.reward_item_name + ' · ' + t('issued_by_vvn')"></h3>
              <span class="badge" :class="!hasVoucher(v) && 'badge-off'" x-text="hasVoucher(v) ? t('earned') : v.qualified + ' / ' + v.needed"></span>
            </div>
            <p x-text="v.label"></p>
            <div class="bar"><div class="bar-fill" :style="'width:' + Math.min(100, Math.floor(v.qualified * 100 / v.needed)) + '%'"></div></div>
            <p class="muted">
              <span x-text="v.window_start && v.window_end ? t('voucher_count', v.qualified, d(v.window_start), d(v.window_end)) : t('voucher_count_any', v.qualified)"></span>
              <span x-show="v.days_left !== null && !hasVoucher(v)" x-text="' · ' + t('qualify_days_left', v.days_left)"></span>
            </p>
            <p class="muted" x-show="v.qualified_advisors.length" x-text="t('counting', v.qualified_advisors.map(a => a.name).join(', '))"></p>
          </div>
        </template>

        <div class="card" x-show="dash.awards.some(a => a.category==='tm7_device')">
          <h3><?php esc_html_e('Advisors qualified for a TM7', 'vorwerk-earning-portal'); ?></h3>
          <ul>
            <template x-for="a in dash.awards.filter(a => a.category==='tm7_device')" :key="a.id">
              <li><strong x-text="a.recipient_name"></strong> <span class="muted" x-text="t('since', d(a.earned_at))"></span></li>
            </template>
          </ul>
          <p class="notice" x-text="t('owner_provides', vnd(dash.tm7_price))"></p>
        </div>

        <div class="card">
          <h3><?php esc_html_e('Advisors', 'vorwerk-earning-portal'); ?></h3>
          <div class="table-wrap">
            <table class="table">
              <thead><tr><th><?php esc_html_e('Name', 'vorwerk-earning-portal'); ?></th><th><?php esc_html_e('Code', 'vorwerk-earning-portal'); ?></th><th><?php esc_html_e('Program', 'vorwerk-earning-portal'); ?></th><th><?php esc_html_e('Enrolled', 'vorwerk-earning-portal'); ?></th><th><?php esc_html_e('Window ends', 'vorwerk-earning-portal'); ?></th><th class="num"><?php esc_html_e('TM7', 'vorwerk-earning-portal'); ?></th><th class="num"><?php esc_html_e('Days left', 'vorwerk-earning-portal'); ?></th><th><?php esc_html_e('Welcome Package', 'vorwerk-earning-portal'); ?></th><th><?php esc_html_e('Status', 'vorwerk-earning-portal'); ?></th></tr></thead>
              <tbody>
                <template x-for="a in dash.advisors.filter(a => a.enrolled)" :key="a.id">
                  <tr>
                    <td><button type="button" class="link-button" x-text="a.name" @click="viewerId=String(a.id); loadDashboard()"></button>
                        <span class="muted" x-show="!a.active">(<?php esc_html_e('inactive', 'vorwerk-earning-portal'); ?>)</span></td>
                    <td x-text="a.code"></td>
                    <td x-text="dash.campaign.name"></td>
                    <td x-text="d(a.enroll_date) || '—'"></td>
                    <td x-text="d(a.window_end_date) || '—'"></td>
                    <td class="num" x-text="a.units"></td>
                    <td class="num" x-text="a.days_left === null ? '—' : a.days_left"></td>
                    <td x-text="a.welcome_package_status ? st(a.welcome_package_status) : '—'"></td>
                    <td><span class="badge" :class="!a.qualified && 'badge-off'" x-text="a.qualified ? t('qualified_one') : st(a.status || 'not_enrolled')"></span></td>
                  </tr>
                </template>
                <tr x-show="!dash.advisors.some(a => a.enrolled)"><td colspan="9" class="muted"><?php esc_html_e('No enrolled Advisors in this program yet.', 'vorwerk-earning-portal'); ?></td></tr>
              </tbody>
            </table>
          </div>
        </div>

        <div class="card" x-show="dash.kpis.units > 0">
          <h3><?php esc_html_e('TM7 sold per Advisor', 'vorwerk-earning-portal'); ?></h3>
          <div :style="'height:' + (60 + Math.min(15, dash.advisors.filter(a => a.units > 0).length) * 36) + 'px'"><canvas></canvas></div>
        </div>
      </div>
    </template>

    <!-- ===================== enroll (create only) ===================== -->
    <div class="stack" x-show="tab==='enroll' && canWrite">
      <form class="card" x-ref="enrollForm" @submit.prevent="reviewEnrollment" x-show="!review">
        <h3><?php esc_html_e('Enroll an Advisor', 'vorwerk-earning-portal'); ?></h3>
        <p class="muted" x-text="t('no_edit_after_submit')"></p>
        <div class="form-row">
          <label class="field"><?php esc_html_e('Program', 'vorwerk-earning-portal'); ?>*
            <select class="input" x-model="enroll.campaign_id" @change="loadAvailable()" required>
              <template x-for="c in campaigns" :key="c.id"><option :value="String(c.id)" :selected="String(c.id)===enroll.campaign_id" x-text="c.name"></option></template>
            </select>
          </label>
          <label class="field" x-show="available.length"><?php esc_html_e('Returning Advisor', 'vorwerk-earning-portal'); ?>
            <select class="input" :value="enroll.advisor_id" @change="pickAdvisor($event.target.value)">
              <option value="">— <?php esc_html_e('new Advisor', 'vorwerk-earning-portal'); ?> —</option>
              <template x-for="a in available" :key="a.id"><option :value="a.id" x-text="a.name + ' · ' + a.advisor_code"></option></template>
            </select>
          </label>
        </div>
        <div class="form-row">
          <label class="field"><?php esc_html_e('Last name', 'vorwerk-earning-portal'); ?>*<input class="input" type="text" x-model="enroll.last_name" maxlength="80" :readonly="locked('last_name')" required></label>
          <label class="field"><?php esc_html_e('First name', 'vorwerk-earning-portal'); ?>*<input class="input" type="text" x-model="enroll.first_name" maxlength="80" :readonly="locked('first_name')" required></label>
        </div>
        <div class="form-row">
          <label class="field"><?php esc_html_e('Date of birth', 'vorwerk-earning-portal'); ?>*<input class="input" type="date" x-model="enroll.dob" :max="today" :readonly="locked('dob')" required></label>
          <label class="field"><?php esc_html_e('Email', 'vorwerk-earning-portal'); ?>*<input class="input" type="email" x-model="enroll.email" :readonly="locked('email')" required></label>
          <label class="field"><?php esc_html_e('Phone', 'vorwerk-earning-portal'); ?>*<input class="input" type="tel" x-model="enroll.phone" maxlength="20" placeholder="0912345678" :readonly="locked('phone')" required></label>
        </div>
        <div class="form-row">
          <label class="field"><?php esc_html_e('Contract signing date', 'vorwerk-earning-portal'); ?>*<input class="input" type="date" x-model="enroll.contract_signed_date" :max="today" required></label>
          <label class="field"><?php esc_html_e('Enroll date', 'vorwerk-earning-portal'); ?>*<input class="input" type="date" x-model="enroll.enroll_date" :min="enrollMin" :max="enrollMax" required>
            <span class="field-hint" x-show="enrollNotOpen" x-text="enrollNotOpen"></span>
            <span class="msg-error" x-show="enrollClosed" x-text="enrollClosed" role="alert"></span></label>
        </div>
        <label class="field">
          <span><?php esc_html_e('Contract attachments', 'vorwerk-earning-portal'); ?>* <span class="field-hint"><?php esc_html_e('PDF, JPG or PNG · up to 5 files · 20 MB each', 'vorwerk-earning-portal'); ?></span></span>
          <input class="input" type="file" x-ref="files" accept=".pdf,.jpg,.jpeg,.png" multiple required @change="pickFiles">
        </label>
        <label class="field" x-show="isAdmin">
          <span><?php esc_html_e('Override reason', 'vorwerk-earning-portal'); ?> <span class="field-hint"><?php esc_html_e('(only if the rules would refuse this)', 'vorwerk-earning-portal'); ?></span></span>
          <input class="input" type="text" x-model="reason" maxlength="255">
        </label>
        <p class="msg-error" x-show="formErr" x-text="formErr" role="alert"></p>
        <div class="form-row"><button class="button-primary" type="submit" :disabled="busy || !!enrollClosed"><?php esc_html_e('Review', 'vorwerk-earning-portal'); ?></button></div>
      </form>

      <template x-if="review">
        <div class="card">
          <h3><?php esc_html_e('Check before submitting', 'vorwerk-earning-portal'); ?></h3>
          <p class="notice"><?php esc_html_e('Only Vorwerk Admin can change this after you submit.', 'vorwerk-earning-portal'); ?></p>
          <div class="table-wrap">
            <table class="table">
              <tbody>
                <tr><th><?php esc_html_e('Program', 'vorwerk-earning-portal'); ?></th><td x-text="enrollProgram && enrollProgram.name"></td></tr>
                <tr><th><?php esc_html_e('Name', 'vorwerk-earning-portal'); ?></th><td x-text="enroll.last_name + ' ' + enroll.first_name"></td></tr>
                <tr><th><?php esc_html_e('Date of birth', 'vorwerk-earning-portal'); ?></th><td x-text="d(enroll.dob)"></td></tr>
                <tr><th><?php esc_html_e('Email', 'vorwerk-earning-portal'); ?></th><td x-text="enroll.email"></td></tr>
                <tr><th><?php esc_html_e('Phone', 'vorwerk-earning-portal'); ?></th><td x-text="enroll.phone"></td></tr>
                <tr><th><?php esc_html_e('Contract signed', 'vorwerk-earning-portal'); ?></th><td x-text="d(enroll.contract_signed_date)"></td></tr>
                <tr><th><?php esc_html_e('Enroll date', 'vorwerk-earning-portal'); ?></th><td x-text="d(enroll.enroll_date)"></td></tr>
                <tr><th x-text="t('window_ends_n', review.window_days)"></th><td x-text="d(review.window_end_date)"></td></tr>
                <tr><th><?php esc_html_e('Files', 'vorwerk-earning-portal'); ?></th><td x-text="fileNames"></td></tr>
              </tbody>
            </table>
          </div>
          <template x-for="w in review.warnings" :key="w"><p class="notice" x-text="w"></p></template>
          <p class="msg-error" x-show="formErr" x-text="formErr" role="alert"></p>
          <div class="form-row">
            <button class="button-primary" type="button" @click="submitEnrollment" :disabled="busy"><?php esc_html_e('Submit enrollment', 'vorwerk-earning-portal'); ?></button>
            <button class="link-button" type="button" @click="review=null"><?php esc_html_e('Back to edit', 'vorwerk-earning-portal'); ?></button>
          </div>
        </div>
      </template>
    </div>

    <!-- ===================== add sales (create only) ===================== -->
    <div class="stack" x-show="tab==='sale' && canWrite">
      <form class="card" @submit.prevent="reviewSale" x-show="!saleReview">
        <h3><?php esc_html_e('Record TM7 sales', 'vorwerk-earning-portal'); ?></h3>
        <p class="muted"><?php esc_html_e('One serial number is one TM7. You cannot edit after saving.', 'vorwerk-earning-portal'); ?></p>
        <div class="form-row">
          <label class="field"><?php esc_html_e('Invoice Date', 'vorwerk-earning-portal'); ?>*<input class="input" type="date" x-model="sale.invoice_date" :max="today" required></label>
          <label class="field"><?php esc_html_e('Invoice Number', 'vorwerk-earning-portal'); ?>*<input class="input" type="text" x-model="sale.invoice_no" maxlength="50" required></label>
          <label class="field"><?php esc_html_e('Program', 'vorwerk-earning-portal'); ?>*
            <select class="input" x-model="campaignId" @change="changeSaleProgram()" :disabled="busy" required>
              <template x-for="c in campaigns" :key="c.id"><option :value="String(c.id)" :selected="String(c.id)===campaignId" x-text="c.name"></option></template>
            </select>
          </label>
          <label class="field"><?php esc_html_e('AD name', 'vorwerk-earning-portal'); ?>*
            <select class="input" x-model="sale.advisor_id" :disabled="!programSellers.length" required>
              <option value="">— <?php esc_html_e('choose Advisor', 'vorwerk-earning-portal'); ?> —</option>
              <template x-for="a in programSellers" :key="a.id"><option :value="a.advisor_id" :selected="String(a.advisor_id)===String(sale.advisor_id)" x-text="a.advisor.name + ' · ' + d(a.enroll_date) + ' → ' + d(a.window_end_date)"></option></template>
            </select>
          </label>
        </div>
        <p class="notice" x-show="!busy && !programSellers.length"><?php esc_html_e('No enrolled Advisors in this program yet.', 'vorwerk-earning-portal'); ?></p>
        <div class="stack">
          <template x-for="(s, i) in sale.serials" :key="i">
            <div class="form-row">
              <label class="field"><?php esc_html_e('Serial Number', 'vorwerk-earning-portal'); ?>*<input class="input" type="text" x-model="sale.serials[i]" maxlength="50" required></label>
              <button class="link-button" type="button" x-show="sale.serials.length > 1" @click="sale.serials.splice(i, 1)"><?php esc_html_e('Remove', 'vorwerk-earning-portal'); ?></button>
            </div>
          </template>
          <div><button class="link-button" type="button" @click="sale.serials.push('')" :disabled="sale.serials.length >= 50">+ <?php esc_html_e('Add another serial number on this invoice', 'vorwerk-earning-portal'); ?></button></div>
        </div>
        <label class="field">
          <span><?php esc_html_e('Invoice attachments', 'vorwerk-earning-portal'); ?><span x-show="!isAdmin">*</span> <span class="field-hint"><?php esc_html_e('Invoice photo or PDF · up to 5 files · 20 MB each', 'vorwerk-earning-portal'); ?></span></span>
          <input class="input" type="file" x-ref="saleFiles" accept=".pdf,.jpg,.jpeg,.png" multiple :required="!isAdmin" @change="pickSaleFiles">
        </label>
        <label class="field" x-show="isAdmin">
          <span><?php esc_html_e('Override reason', 'vorwerk-earning-portal'); ?> <span class="field-hint"><?php esc_html_e('(only if the rules would refuse this)', 'vorwerk-earning-portal'); ?></span></span>
          <input class="input" type="text" x-model="reason" maxlength="255">
        </label>
        <p class="msg-error" x-show="formErr" x-text="formErr" role="alert"></p>
        <div class="form-row"><button class="button-primary" type="submit" :disabled="busy || !programSellers.length"><?php esc_html_e('Review', 'vorwerk-earning-portal'); ?></button></div>
      </form>

      <template x-if="saleReview">
        <div class="card">
          <h3><?php esc_html_e('Check before saving', 'vorwerk-earning-portal'); ?></h3>
          <p class="notice"><?php esc_html_e('Only Vorwerk Admin can change or void this after you save.', 'vorwerk-earning-portal'); ?></p>
          <div class="table-wrap">
            <table class="table">
              <tbody>
                <tr><th><?php esc_html_e('AD name', 'vorwerk-earning-portal'); ?></th><td x-text="saleReview.advisor_name"></td></tr>
                <tr><th><?php esc_html_e('Program', 'vorwerk-earning-portal'); ?></th><td x-text="saleReview.campaign_name"></td></tr>
                <tr><th><?php esc_html_e('Invoice Date', 'vorwerk-earning-portal'); ?></th><td x-text="d(saleReview.invoice_date)"></td></tr>
                <tr><th><?php esc_html_e('Invoice Number', 'vorwerk-earning-portal'); ?></th><td x-text="saleReview.invoice_no"></td></tr>
                <tr><th><?php esc_html_e('Serial Number(s)', 'vorwerk-earning-portal'); ?></th><td x-text="saleReview.serials.join(', ')"></td></tr>
                <tr><th><?php esc_html_e('TM7 units', 'vorwerk-earning-portal'); ?></th><td x-text="saleReview.serials.length"></td></tr>
                <tr><th><?php esc_html_e('Files', 'vorwerk-earning-portal'); ?></th><td x-text="(saleReview.files || []).join(', ') || '—'"></td></tr>
              </tbody>
            </table>
          </div>
          <template x-for="w in (saleReview.warnings || [])" :key="w"><p class="notice" x-text="w"></p></template>
          <p class="msg-error" x-show="formErr" x-text="formErr" role="alert"></p>
          <div class="form-row">
            <button class="button-primary" type="button" @click="submitSale" :disabled="busy"><?php esc_html_e('Save sales', 'vorwerk-earning-portal'); ?></button>
            <button class="link-button" type="button" @click="saleReview=null"><?php esc_html_e('Back to edit', 'vorwerk-earning-portal'); ?></button>
          </div>
        </div>
      </template>
    </div>

    <!-- ===================== records (read only) ===================== -->
    <div class="stack" x-show="tab==='records' && canRead">
      <div class="export-row" x-show="cfg.export">
        <span class="muted"><?php esc_html_e('Download as CSV:', 'vorwerk-earning-portal'); ?></span>
        <template x-for="ds in ['enrollments', 'sales', 'rewards']" :key="ds">
          <form method="post" :action="cfg.export && cfg.export.url">
            <input type="hidden" name="action" :value="cfg.export && cfg.export.action">
            <input type="hidden" name="_wpnonce" :value="cfg.export && cfg.export.nonce">
            <input type="hidden" name="dataset" :value="ds">
            <input type="hidden" name="campaign_id" :value="campaignId">
            <input type="hidden" name="studio_id" :value="studioId">
            <button type="submit" class="link-button" x-text="t('export_' + ds)"></button>
          </form>
        </template>
      </div>
      <div class="card">
        <h3><?php esc_html_e('Enrollments', 'vorwerk-earning-portal'); ?></h3>
        <div class="table-wrap">
          <table class="table">
            <thead><tr><th><?php esc_html_e('Advisor', 'vorwerk-earning-portal'); ?></th><th><?php esc_html_e('Email', 'vorwerk-earning-portal'); ?></th><th><?php esc_html_e('Enrolled', 'vorwerk-earning-portal'); ?></th><th><?php esc_html_e('Contract signed', 'vorwerk-earning-portal'); ?></th><th><?php esc_html_e('Window ends', 'vorwerk-earning-portal'); ?></th><th><?php esc_html_e('Attachments', 'vorwerk-earning-portal'); ?></th></tr></thead>
            <tbody>
              <template x-for="e in enrollments" :key="e.id">
                <tr>
                  <td x-text="e.advisor.name"></td><td x-text="e.advisor.email"></td><td x-text="d(e.enroll_date)"></td>
                  <td x-text="d(e.contract_signed_date)"></td><td x-text="d(e.window_end_date)"></td>
                  <td>
                    <template x-for="f in (e.attachments || [])" :key="f.id">
                      <div><button type="button" class="link-button" x-text="f.name" @click="download('enrollments/' + e.id + '/attachments/' + f.id, f)"></button></div>
                    </template>
                  </td>
                </tr>
              </template>
              <tr x-show="!enrollments.length"><td colspan="6" class="muted"><?php esc_html_e('No enrollments yet.', 'vorwerk-earning-portal'); ?></td></tr>
            </tbody>
          </table>
        </div>
      </div>
      <div class="card">
        <h3><?php esc_html_e('Sales', 'vorwerk-earning-portal'); ?></h3>
        <p class="muted" x-show="campaign" x-text="campaign && campaign.name"></p>
        <div class="table-wrap">
          <table class="table">
            <thead><tr><th><?php esc_html_e('Invoice date', 'vorwerk-earning-portal'); ?></th><th><?php esc_html_e('Invoice number', 'vorwerk-earning-portal'); ?></th><th><?php esc_html_e('Serial number', 'vorwerk-earning-portal'); ?></th><th><?php esc_html_e('AD name', 'vorwerk-earning-portal'); ?></th><th><?php esc_html_e('Status', 'vorwerk-earning-portal'); ?></th><th><?php esc_html_e('Attachments', 'vorwerk-earning-portal'); ?></th></tr></thead>
            <tbody>
              <template x-for="s in sales" :key="s.id">
                <tr><td x-text="d(s.invoice_date)"></td><td x-text="s.invoice_no"></td><td x-text="s.serial_no"></td><td x-text="s.advisor_name"></td>
                    <td><span class="badge" :class="!s.counted && 'badge-off'" x-text="saleState(s)"></span></td>
                    <td>
                      <template x-for="f in (s.attachments || [])" :key="f.id">
                        <div><button type="button" class="link-button" x-text="f.name" @click="download('sales/' + s.id + '/attachments/' + f.id, f)"></button></div>
                      </template>
                    </td></tr>
              </template>
              <tr x-show="!sales.length"><td colspan="6" class="muted"><?php esc_html_e('No sales recorded yet.', 'vorwerk-earning-portal'); ?></td></tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>
    <!-- ===================== my profile (read only) ===================== -->
    <div class="stack" x-show="tab==='profile'">
      <div class="card">
        <h3><?php esc_html_e('My profile', 'vorwerk-earning-portal'); ?></h3>
        <div class="table-wrap">
          <table class="table">
            <tbody>
              <tr><th><?php esc_html_e('Name', 'vorwerk-earning-portal'); ?></th><td x-text="(me && me.profile && me.profile.name) || (me && me.name)"></td></tr>
              <tr><th><?php esc_html_e('Role', 'vorwerk-earning-portal'); ?></th><td x-text="isStaff ? (isAdmin ? t('vorwerk_admin') : t('sale_admin')) : (isOwner ? t('studio_owner') : t('advisor'))"></td></tr>
              <tr><th><?php esc_html_e('Email', 'vorwerk-earning-portal'); ?></th><td x-text="(me && me.profile && me.profile.email) || (me && me.email) || '—'"></td></tr>
              <tr x-show="me && me.profile"><th><?php esc_html_e('Phone', 'vorwerk-earning-portal'); ?></th><td x-text="(me && me.profile && me.profile.phone) || '—'"></td></tr>
              <tr x-show="me && me.profile"><th><?php esc_html_e('Code', 'vorwerk-earning-portal'); ?></th><td x-text="(me && me.profile && me.profile.advisor_code) || '—'"></td></tr>
              <tr x-show="me && me.studio_name"><th>Studio</th><td x-text="me && me.studio_name"></td></tr>
              <tr x-show="me && me.profile"><th><?php esc_html_e('Join date', 'vorwerk-earning-portal'); ?></th><td x-text="(me && me.profile && d(me.profile.join_date)) || '—'"></td></tr>
              <tr x-show="me && me.profile"><th><?php esc_html_e('Status', 'vorwerk-earning-portal'); ?></th><td x-text="me && me.profile && st(me.profile.status)"></td></tr>
            </tbody>
          </table>
        </div>
        <p class="muted"><?php esc_html_e('To change these details, contact Vorwerk Admin.', 'vorwerk-earning-portal'); ?></p>
      </div>
    </div>

    <!-- ===================== change password ===================== -->
    <div class="stack" x-show="tab==='password'">
      <form class="card" @submit.prevent="changePassword" autocomplete="off">
        <h3><?php esc_html_e('Change password', 'vorwerk-earning-portal'); ?></h3>
        <label class="field"><?php esc_html_e('Current password', 'vorwerk-earning-portal'); ?>*<input class="input" type="password" x-model="pw.current" autocomplete="current-password" required></label>
        <label class="field"><?php esc_html_e('New password', 'vorwerk-earning-portal'); ?>*<input class="input" type="password" x-model="pw.next" autocomplete="new-password" minlength="8" required></label>
        <label class="field"><?php esc_html_e('Confirm new password', 'vorwerk-earning-portal'); ?>*<input class="input" type="password" x-model="pw.confirm" autocomplete="new-password" minlength="8" required></label>
        <p class="muted"><?php esc_html_e('At least 8 characters. You will stay signed in here and be signed out on other devices.', 'vorwerk-earning-portal'); ?></p>
        <p class="msg-error" x-show="formErr" x-text="formErr" role="alert"></p>
        <div class="form-row"><button class="button-primary" type="submit" :disabled="busy"><?php esc_html_e('Update password', 'vorwerk-earning-portal'); ?></button></div>
      </form>
    </div>

    <!-- ===================== notifications ===================== -->
    <div class="stack" x-show="tab==='notifications'">
      <div class="card">
        <div class="card-head">
          <h3><?php esc_html_e('Notifications', 'vorwerk-earning-portal'); ?></h3>
          <button type="button" class="link-button" x-show="unread" @click="markAllRead()" :disabled="busy"><?php esc_html_e('Mark all as read', 'vorwerk-earning-portal'); ?></button>
        </div>
        <ul class="notes">
          <template x-for="n in notes" :key="n.id">
            <li class="note" :class="n.fresh && 'note-new'">
              <span class="note-icon" x-text="n.event==='reward.earned' ? '🎁' : '📝'" aria-hidden="true"></span>
              <div class="note-text">
                <p class="note-title"><strong x-text="n.title"></strong> <span class="badge" x-show="n.fresh"><?php esc_html_e('New', 'vorwerk-earning-portal'); ?></span></p>
                <p x-text="n.body"></p>
                <p class="muted">
                  <span x-text="when(n.created_at)"></span>
                  <span class="badge" :class="n.email_status!=='sent' && 'badge-off'" x-show="n.email_status && n.email_status!=='off'"
                        x-text="n.email_status==='sent' ? t('email_sent') : t('email_failed')"></span>
                </p>
              </div>
            </li>
          </template>
        </ul>
        <p class="muted" x-show="!notes.length && !busy"><?php esc_html_e('No notifications yet.', 'vorwerk-earning-portal'); ?></p>
        <div class="form-row" x-show="notes.length < notesTotal">
          <button type="button" class="link-button" @click="loadNotes(true)" :disabled="busy"><?php esc_html_e('Show older', 'vorwerk-earning-portal'); ?></button>
        </div>
      </div>
    </div>
  </div>
</section>
