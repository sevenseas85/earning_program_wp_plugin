<?php
defined('ABSPATH') || exit;
?>
<div class="wrap" x-data="vwCampaign" x-cloak>
  <h1>Campaign &amp; Rules</h1>
  <?php if ($readonly) : ?><div class="notice notice-info inline"><p>Read-only access: you can view and export, but not change anything.</p></div><?php endif; ?>
  <div class="vw-ok" x-show="msg" x-text="msg"></div>
  <div class="vw-errs" x-show="err" x-text="err"></div>
  <?php require __DIR__ . '/admin-program.php'; ?>

  <template x-if="form">
    <form class="vw-card" @submit.prevent="save()">
      <h2><span x-text="form.code"></span></h2>
      <fieldset class="vw-fs" :disabled="ro">
      <div class="vw-grid">
        <label>Name<input type="text" x-model="form.name" required></label>
        <label>Program start<input type="date" x-model="form.start_date" required></label>
        <label>Program end<input type="date" x-model="form.end_date" required></label>
        <label>Lock date <small>(sales entry stops)</small><input type="date" x-model="form.lock_date" required></label>
        <label>Enrollment opens <small>(first enroll date allowed)</small><input type="date" x-model="form.enroll_open_date"></label>
        <label>Enrollment expires <small>(Studio Owners cannot enroll after this date; Admin can)</small><input type="date" x-model="form.enroll_close_date"></label>
        <label><input type="checkbox" :checked="!!form.enroll_period_strict" @change="form.enroll_period_strict = $event.target.checked ? 1 : 0"> Enforce enrollment period (enroll date inside it; no Studio Owner enrollment after expiry)</label>
        <label>Enroll date at most N days back <small>(Studio Owners; empty = no limit)</small><input type="number" min="0" max="365" step="1" x-model="form.enroll_backdate_days"></label>
        <label><input type="checkbox" :checked="!!form.window_cap_at_end" @change="form.window_cap_at_end = $event.target.checked ? 1 : 0"> Windows end at the program end date</label>
        <label>Status<select x-model="form.status"><option value="draft">Draft</option><option value="active">Active</option><option value="locked">Locked</option><option value="archived">Archived</option></select></label>
      </div>
      <p x-show="!ro"><button class="button button-primary" :disabled="busy">Save campaign</button>
        <button type="button" class="button" :disabled="busy || !!copy" @click="startCopy()">Copy this program…</button>
        <a class="button" x-show="page" :href="page && page.url">Edit program page</a>
        <span class="description" x-show="page && !page.published">The program page is a draft: people do not see it in the portal until you publish it.</span></p>
      </fieldset>
    </form>
  </template>

  <template x-if="copy && !ro">
    <form class="vw-card" id="vw-copy" @submit.prevent="createCopy()">
      <h2>New program from <span x-text="copy.source_name"></span></h2>
      <p class="description">Every rule (active and inactive) and the settings of this program are copied: enrollment period enforcement, enroll date limit, windows end at the program end. The new program is created as <strong>Draft</strong>. Check each rule, then activate it.</p>
      <div class="vw-grid">
        <label>Code <small>(capital letters, digits, "-"; cannot be changed later)</small><input type="text" x-model="copy.campaign_code" maxlength="50" pattern="[A-Za-z0-9][A-Za-z0-9\-]{1,49}" required></label>
        <label>Name<input type="text" x-model="copy.name" maxlength="255" required></label>
        <label>Program start<input type="date" x-model="copy.start_date" required></label>
        <label>Program end<input type="date" x-model="copy.end_date" required></label>
        <label>Lock date <small>(sales entry stops)</small><input type="date" x-model="copy.lock_date" required></label>
        <label>Enrollment opens<input type="date" x-model="copy.enroll_open_date"></label>
        <label>Enrollment expires<input type="date" x-model="copy.enroll_close_date"></label>
      </div>
      <h3>Rule dates</h3>
      <table class="widefat striped">
        <thead><tr><th>Rule</th><th>Status</th><th>From</th><th>To</th></tr></thead>
        <tbody>
          <template x-for="r in copy.rules" :key="r.source_rule_id">
            <tr>
              <td x-text="r.label"></td>
              <td x-text="r.active ? 'active' : 'inactive'"></td>
              <td><input type="date" x-model="r.fixed_window_start" :title="r.metric === 'enrollment' ? 'Enrolled on or after (empty = no limit)' : 'Fixed window from (empty = enroll date)'"></td>
              <td><input type="date" x-model="r.fixed_window_end" :title="r.metric === 'enrollment' ? 'Enrolled on or before (empty = no limit)' : 'Fixed window to (empty = days from enroll)'">
                  <div class="vw-errs" x-show="welcomeOutside({ metric_basis: r.metric, fixed_window_start: r.fixed_window_start, fixed_window_end: r.fixed_window_end }, copy)">Outside the enrollment period: no one would get this gift.</div></td>
            </tr>
          </template>
        </tbody>
      </table>
      <p class="description">Welcome gift rules: the dates are the enroll dates that get the gift. TM7 and Studio Owner rules: the fixed sales window. Empty "From" = the Advisor's enroll date; empty "To" = the window in days (no limit for the welcome gift).</p>
      <p><button class="button button-primary" :disabled="busy">Create program</button>
        <button type="button" class="button" :disabled="busy" @click="copy = null">Cancel</button></p>
    </form>
  </template>

  <template x-for="r in rules" :key="r.id">
    <form class="vw-card" @submit.prevent="saveRule(r)">
      <h2><span x-text="r.rule_label"></span> <span class="vw-badge" :class="r.saved_active ? 'active' : 'archived'" x-text="r.saved_active ? 'active' : 'inactive'"></span></h2>
      <p class="description" x-text="(r.target_role==='advisor' ? 'Advisor' : 'Studio Owner') + ' · ' + r.metric_basis.replaceAll('_',' ') + ' · ' + r.reward_category.replaceAll('_',' ') + ' · funded by ' + (r.reward_funded_by==='vvn' ? 'Vorwerk Vietnam' : 'Studio Owner')"></p>
      <p class="description" x-show="r.metric_basis==='enrollment'" x-text="'Welcome gifts earned so far: ' + welcomeCount + ' (one per eligible enrollment, no limit)'"></p>
      <fieldset class="vw-fs" :disabled="ro">
      <div class="vw-grid">
        <label>Label<input type="text" x-model="r.rule_label" maxlength="150" required></label>
        <label>Reward / gift name<input type="text" x-model="r.reward_item_name" maxlength="150"></label>
        <label>Reward value<input type="number" min="0" step="1" x-model="r.reward_value" required></label>
        <label x-show="r.reward_category==='tm7_device'">Price excl. VAT (information)<input type="number" min="0" step="1" x-model="r.reward_unit_cost_excl_vat" :disabled="r.reward_category!=='tm7_device'"></label>
        <label x-show="r.metric_basis!=='enrollment'"><span x-text="r.metric_basis==='active_advisors_count' ? 'Advisors needed' : 'TM7 needed'"></span><input type="number" min="1" x-model="r.min_units" :disabled="r.metric_basis==='enrollment'"></label>
        <label x-show="r.metric_basis==='enrollment'">Enrolled on or after <small>(empty = no limit)</small><input type="date" x-model="r.fixed_window_start" :disabled="r.metric_basis!=='enrollment'"></label>
        <label x-show="r.metric_basis==='enrollment'">Enrolled on or before <small>(empty = no limit)</small><input type="date" x-model="r.fixed_window_end" :disabled="r.metric_basis!=='enrollment'"></label>
        <label x-show="r.metric_basis==='active_advisors_count'">TM7 per Advisor<input type="number" min="1" x-model="r.qualifier_min_units" :disabled="r.metric_basis!=='active_advisors_count'"></label>
        <label x-show="r.metric_basis==='personal_units'">Window (days from enroll) <small>(used when there is no fixed end)</small><input type="number" min="1" x-model="r.window_days" :disabled="r.metric_basis!=='personal_units'"></label>
        <label x-show="r.metric_basis==='active_advisors_count' || r.metric_basis==='personal_units'">Fixed window from <small x-show="r.metric_basis==='personal_units'">(empty = enroll date)</small><input type="date" x-model="r.fixed_window_start" :disabled="r.metric_basis!=='active_advisors_count' &amp;&amp; r.metric_basis!=='personal_units'"></label>
        <label x-show="r.metric_basis==='active_advisors_count' || r.metric_basis==='personal_units'">Fixed window to <small x-show="r.metric_basis==='personal_units'">(empty = days from enroll; same date for every Advisor)</small><input type="date" x-model="r.fixed_window_end" :disabled="r.metric_basis!=='active_advisors_count' &amp;&amp; r.metric_basis!=='personal_units'"></label>
      </div>
      <div class="vw-errs" x-show="welcomeOutside(r, form)">No enrollment in this program can get this gift: the gift dates are outside the enrollment period.</div>
      <p><label><input type="checkbox" :checked="!!r.is_active" @change="r.is_active = $event.target.checked ? 1 : 0"> Active</label>
        <strong x-show="!!r.is_active !== !!r.saved_active"> Not saved yet: click "Save rule".</strong></p>
      <p x-show="!ro"><button class="button" :disabled="busy">Save rule</button></p>
      </fieldset>
    </form>
  </template>
</div>
