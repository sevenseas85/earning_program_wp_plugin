<?php
defined('ABSPATH') || exit;
?>
<div class="wrap" x-data="vwAudit" x-cloak>
  <h1 class="wp-heading-inline">Audit Log</h1>
  <hr class="wp-header-end">
  <div class="vw-card">
    <div class="vw-toolbar">
      <input type="search" placeholder="Search action, table, user, IP, values…" x-model="search" @keydown.enter.prevent="doSearch()" style="min-width:320px">
      <button class="button" @click="doSearch()">Search</button>
      <span x-text="total + ' entries'" style="margin-left:12px;color:#646970"></span>
      <?php \Vorwerk\Portal\Admin\AdminPages::export_button('audit', false); ?>
    </div>
    <div class="vw-errs" x-show="err" x-text="err"></div>
    <table class="widefat striped">
      <thead><tr><th>When</th><th>User</th><th>Action</th><th>Table</th><th>Record</th><th>Change</th><th>IP</th></tr></thead>
      <tbody>
        <template x-for="a in items" :key="a.id">
          <tr>
            <td x-text="a.created_at"></td>
            <td x-text="a.display_name || ('#' + a.user_id)"></td>
            <td><span x-text="a.action_type"></span><br><small x-text="a.reason || ''"></small></td><td x-text="a.target_table"></td><td x-text="a.record_id"></td>
            <td>
              <details x-show="a.old_value || a.new_value">
                <summary>View</summary>
                <div x-show="a.old_value"><strong>Before</strong><pre class="vw-pre" x-text="pretty(a.old_value)"></pre></div>
                <div x-show="a.new_value"><strong>After</strong><pre class="vw-pre" x-text="pretty(a.new_value)"></pre></div>
              </details>
            </td>
            <td x-text="a.ip_address"></td>
          </tr>
        </template>
        <tr x-show="!items.length"><td colspan="7">No entries.</td></tr>
      </tbody>
    </table>
    <p>
      <button class="button" @click="go(page-1)" :disabled="page<=1">‹ Prev</button>
      <span x-text="' Page ' + page + ' of ' + pages + ' '"></span>
      <button class="button" @click="go(page+1)" :disabled="page>=pages">Next ›</button>
    </p>
  </div>
</div>
