<?php
defined('ABSPATH') || exit;
?>
<div class="wrap" x-data="vwSales" x-cloak>
  <h1 class="wp-heading-inline">Sales</h1>
  <hr class="wp-header-end">
  <?php if ($readonly) : ?><div class="notice notice-info inline"><p>Read-only access: you can view and export, but not change anything.</p></div><?php endif; ?>
  <div class="vw-ok" x-show="msg" x-text="msg"></div>
  <div class="vw-errs" x-show="err" x-text="err"></div>
  <?php require __DIR__ . '/admin-program.php'; ?>

  <form class="vw-card" @submit.prevent="add($event)" x-show="!ro">
    <h2>Record sales</h2>
    <div class="vw-grid">
      <label>AD name
        <select x-model="form.advisor_id" required>
          <option value="">— choose —</option>
          <template x-for="e in enrollments" :key="e.advisor_id"><option :value="e.advisor_id" x-text="e.advisor.name + ' · ' + e.studio_name"></option></template>
        </select>
      </label>
      <label>Invoice Date<input type="date" x-model="form.invoice_date" :max="today" required></label>
      <label>Invoice Number<input type="text" x-model="form.invoice_no" maxlength="50" required></label>
      <label>Serial Number(s) <small>(one per line)</small><textarea x-model="form.serials" rows="3" required></textarea></label>
      <label>Invoice files <small>(PDF, JPG or PNG; without a file give an override reason)</small><input type="file" accept=".pdf,.jpg,.jpeg,.png" multiple></label>
      <label>Override reason <small>(only if outside the rules)</small><input type="text" x-model="form.reason" maxlength="255"></label>
    </div>
    <p><button class="button button-primary" :disabled="busy">Save sales</button></p>
  </form>

  <template x-if="edit">
    <form class="vw-card" @submit.prevent="save()">
      <h2 x-text="'Correct sale ' + edit.serial_no"></h2>
      <div class="vw-grid">
        <label>AD name
          <select x-model="edit.advisor_id">
            <template x-for="e in enrollments" :key="e.advisor_id"><option :value="e.advisor_id" :selected="e.advisor_id==edit.advisor_id" x-text="e.advisor.name"></option></template>
          </select>
        </label>
        <label>Invoice Date<input type="date" x-model="edit.invoice_date" :max="today" required></label>
        <label>Invoice Number<input type="text" x-model="edit.invoice_no" maxlength="50" required></label>
        <label>Serial Number<input type="text" x-model="edit.serial_no" maxlength="50" required></label>
        <label>Status<select x-model="edit.status"><option value="valid">Valid</option><option value="voided">Voided</option></select></label>
        <label>Reason for this change<input type="text" x-model="edit.reason" maxlength="255" required></label>
      </div>
      <p><button class="button button-primary" :disabled="busy">Save</button> <button type="button" class="button" @click="edit=null">Cancel</button></p>
    </form>
  </template>

  <div class="vw-card">
    <div class="vw-toolbar"><input type="search" placeholder="Search serial, invoice, AD name…" x-model="search"> <?php \Vorwerk\Portal\Admin\AdminPages::export_button('sales'); ?></div>
    <table class="widefat striped">
      <thead><tr><th>Invoice date</th><th>Invoice number</th><th>Serial number</th><th>AD name</th><th>Status</th><th>Files</th><th></th></tr></thead>
      <tbody>
        <template x-for="s in filtered" :key="s.id">
          <tr>
            <td x-text="s.invoice_date"></td><td x-text="s.invoice_no"></td><td x-text="s.serial_no"></td><td x-text="s.advisor_name"></td>
            <td><span class="vw-badge" :class="s.status==='valid' ? 'active' : 'archived'" x-text="s.status === 'valid' && !s.counted ? 'valid, not counted' : s.status"></span></td>
            <td><template x-for="f in (s.attachments || [])" :key="f.id"><div><a href="#" x-text="f.name" @click.prevent="download(s.id, f)"></a></div></template></td>
            <td><a href="#" x-show="!ro" @click.prevent="edit={...s, reason:''}">Edit / void</a></td>
          </tr>
        </template>
        <tr x-show="!filtered.length"><td colspan="7">No sales.</td></tr>
      </tbody>
    </table>
  </div>
</div>
