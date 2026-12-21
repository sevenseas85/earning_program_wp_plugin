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
      <p x-show="!ro"><button class="button button-primary" :disabled="busy">Save campaign</button></p>
      </fieldset>
    </form>
  </template>

  <template x-for="r in rules" :key="r.id">
    <form class="vw-card" @submit.prevent="saveRule(r)">
      <h2><span x-text="r.rule_label"></span> <span class="vw-badge" :class="r.is_active ? 'active' : 'archived'" x-text="r.is_active ? 'active' : 'inactive'"></span></h2>
      <p class="description" x-text="(r.target_role==='advisor' ? 'Advisor' : 'Studio Owner') + ' · ' + r.metric_basis.replaceAll('_',' ') + ' · ' + r.reward_category.replaceAll('_',' ') + ' · funded by ' + (r.reward_funded_by==='vvn' ? 'Vorwerk Vietnam' : 'Studio Owner')"></p>
      <p class="description" x-show="r.metric_basis==='enrollment'" x-text="'Welcome gifts earned so far: ' + welcomeCount + ' (one per eligible enrollment, no limit)'"></p>
      <fieldset class="vw-fs" :disabled="ro">
      <div class="vw-grid">
        <label>Label<input type="text" x-model="r.rule_label" maxlength="150" required></label>
        <label>Reward / gift name<input type="text" x-model="r.reward_item_name" maxlength="150"></label>
        <label>Reward value<input type="number" min="0" step="1" x-model="r.reward_value" required></label>
        <label x-show="r.reward_category==='tm7_device'">Price excl. VAT (information)<input type="number" min="0" step="1" x-model="r.reward_unit_cost_excl_vat" :disabled="r.reward_category!=='tm7_device'"></label>
        <label x-show="r.metric_basis!=='enrollment'"><span x-text="r.metric_basis==='active_advisors_count' ? 'Advisors needed' : 'TM7 needed'"></span><input type="number" min="1" x-model="r.min_units" :disabled="r.metric_basis==='enrollment'"></label>
        <label x-show="r.metric_basis==='enrollment'">Enrolled on or before <small>(empty = no limit)</small><input type="date" x-model="r.fixed_window_end" :disabled="r.metric_basis!=='enrollment'"></label>
        <label x-show="r.metric_basis==='active_advisors_count'">TM7 per Advisor<input type="number" min="1" x-model="r.qualifier_min_units" :disabled="r.metric_basis!=='active_advisors_count'"></label>
        <label x-show="r.metric_basis==='personal_units'">Window (days from enroll) <small>(used when there is no fixed end)</small><input type="number" min="1" x-model="r.window_days" :disabled="r.metric_basis!=='personal_units'"></label>
        <label x-show="r.metric_basis==='active_advisors_count' || r.metric_basis==='personal_units'">Fixed window from <small x-show="r.metric_basis==='personal_units'">(empty = enroll date)</small><input type="date" x-model="r.fixed_window_start" :disabled="r.metric_basis!=='active_advisors_count' &amp;&amp; r.metric_basis!=='personal_units'"></label>
        <label x-show="r.metric_basis==='active_advisors_count' || r.metric_basis==='personal_units'">Fixed window to <small x-show="r.metric_basis==='personal_units'">(empty = days from enroll; same date for every Advisor)</small><input type="date" x-model="r.fixed_window_end" :disabled="r.metric_basis!=='active_advisors_count' &amp;&amp; r.metric_basis!=='personal_units'"></label>
      </div>
      <p><label><input type="checkbox" :checked="!!r.is_active" @change="r.is_active = $event.target.checked ? 1 : 0"> Active</label></p>
      <p x-show="!ro"><button class="button" :disabled="busy">Save rule</button></p>
      </fieldset>
    </form>
  </template>
</div>
