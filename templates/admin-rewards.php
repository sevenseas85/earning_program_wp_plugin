<?php
defined('ABSPATH') || exit;
?>
<div class="wrap" x-data="vwRewards" x-cloak>
  <h1 class="wp-heading-inline">Rewards</h1>
  <hr class="wp-header-end">
  <div class="vw-ok" x-show="msg" x-text="msg"></div>
  <div class="vw-errs" x-show="err" x-text="err"></div>
  <div class="vw-card">
    <p class="description">Awards are created automatically when someone qualifies. The portal does not track delivery or purchase.</p>
    <p>
      <select x-model="status" @change="load()"><option value="">All</option><option value="earned">Earned</option><option value="cancelled">Cancelled</option></select>
      <button class="button" @click="exportCsv()" :disabled="!rows.length">Export CSV</button>
    </p>
    <table class="widefat striped">
      <thead><tr><th>Earned</th><th>Recipient</th><th>Studio</th><th>Reward</th><th>Value (VND)</th><th>Funded by</th><th>Status</th><th></th></tr></thead>
      <tbody>
        <template x-for="a in rows" :key="a.id">
          <tr>
            <td x-text="a.earned_at"></td>
            <td><span x-text="a.recipient_name"></span> <small x-text="a.recipient_code"></small></td>
            <td x-text="a.studio_name"></td><td x-text="a.item"></td>
            <td x-text="a.amount_vnd === null ? '' : Number(a.amount_vnd).toLocaleString('vi-VN')"></td>
            <td x-text="a.funded_by==='vvn' ? 'Vorwerk Vietnam' : 'Studio Owner'"></td>
            <td><span class="vw-badge" :class="a.status==='earned' ? 'active' : 'archived'" x-text="a.status"></span></td>
            <td><a href="#" class="vw-danger" x-show="a.status==='earned'" @click.prevent="cancel(a)">Cancel</a></td>
          </tr>
        </template>
        <tr x-show="!rows.length"><td colspan="8">No awards.</td></tr>
      </tbody>
    </table>
  </div>
</div>
