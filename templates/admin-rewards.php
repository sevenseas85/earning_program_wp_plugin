<?php
defined('ABSPATH') || exit;
?>
<div class="wrap" x-data="vwRewards" x-cloak>
  <h1 class="wp-heading-inline">Rewards</h1>
  <hr class="wp-header-end">
  <?php if ($readonly) : ?><div class="notice notice-info inline"><p>Read-only access: you can view and export, but not change anything.</p></div><?php endif; ?>
  <div class="vw-ok" x-show="msg" x-text="msg"></div>
  <div class="vw-errs" x-show="err" x-text="err"></div>
  <?php require __DIR__ . '/admin-program.php'; ?>
  <template x-if="edit">
    <div class="vw-card">
      <h2 x-text="'Delivery: ' + edit.item + ' for ' + edit.name"></h2>
      <form @submit.prevent="saveDelivery()">
        <div class="vw-grid">
          <label>Delivery date<input type="date" x-model="edit.delivered_at" :max="today" required></label>
          <label>Note <small>(optional)</small><input type="text" x-model="edit.note" maxlength="255"></label>
          <label x-show="edit.was">Reason for this change<input type="text" x-model="edit.reason" maxlength="255" :required="!!edit.was"></label>
        </div>
        <p>
          <button class="button button-primary" :disabled="busy">Save</button>
          <button type="button" class="button" x-show="edit.was" @click="saveDelivery(true)" :disabled="busy">Undo delivery</button>
          <button type="button" class="button" @click="edit=null">Close</button>
        </p>
      </form>
    </div>
  </template>
  <div class="vw-card">
    <p class="description">Awards are created automatically when someone qualifies. Mark each reward once it has been handed over. Delivery is visible to Admins only (the Welcome Package also shows as Sent in the portal).</p>
    <div class="vw-toolbar">
      <select x-model="status" @change="load()"><option value="">All</option><option value="earned">Earned</option><option value="cancelled">Cancelled</option></select>
      <select x-model="delivery"><option value="">All deliveries</option><option value="pending">Not delivered</option><option value="delivered">Delivered</option></select>
      <button class="button" @click="exportCsv()" :disabled="!shown.length">Export shown (CSV)</button>
      <?php \Vorwerk\Portal\Admin\AdminPages::export_button('rewards'); ?>
      <span x-text="'Earned awards: ' + counts.done + ' delivered, ' + counts.pending + ' not delivered'"></span>
    </div>
    <table class="widefat striped">
      <thead><tr><th>Earned</th><th>Recipient</th><th>Studio</th><th>Reward</th><th>Value (VND)</th><th>Funded by</th><th>Status</th><th>Delivery</th><th></th></tr></thead>
      <tbody>
        <template x-for="a in shown" :key="a.id">
          <tr>
            <td x-text="a.earned_at"></td>
            <td><span x-text="a.recipient_name"></span> <small x-text="a.recipient_code"></small></td>
            <td x-text="a.studio_name"></td><td x-text="a.item"></td>
            <td x-text="a.amount_vnd === null ? '' : Number(a.amount_vnd).toLocaleString('vi-VN')"></td>
            <td x-text="a.funded_by==='vvn' ? 'Vorwerk Vietnam' : 'Studio Owner'"></td>
            <td><span class="vw-badge" :class="a.status==='earned' ? 'active' : 'archived'" x-text="a.status"></span></td>
            <td>
              <span class="vw-badge" x-show="a.delivered_at || a.status==='earned'" :class="a.delivered_at ? 'active' : 'inactive'" x-text="a.delivered_at ? 'Delivered ' + a.delivered_at : 'Not delivered'"></span>
              <small x-show="a.delivery_note" x-text="a.delivery_note"></small>
              <a href="#" x-show="!ro && a.status==='earned'" @click.prevent="mark(a)" x-text="a.delivered_at ? 'Edit' : 'Mark delivered'"></a>
            </td>
            <td><a href="#" class="vw-danger" x-show="!ro && a.status==='earned'" @click.prevent="cancel(a)">Cancel</a></td>
          </tr>
        </template>
        <tr x-show="!shown.length"><td colspan="9">No awards.</td></tr>
      </tbody>
    </table>
  </div>
</div>
