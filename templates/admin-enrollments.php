<?php
defined('ABSPATH') || exit;
?>
<div class="wrap" x-data="vwEnrollments" x-cloak>
  <h1 class="wp-heading-inline">Enrollments</h1>
  <button class="page-title-action" x-show="!ro" @click="add()">New enrollment</button>
  <hr class="wp-header-end">
  <?php if ($readonly) : ?><div class="notice notice-info inline"><p>Read-only access: you can view and export, but not change anything.</p></div><?php endif; ?>
  <div class="vw-ok" x-show="msg" x-text="msg"></div>
  <div class="vw-errs" x-show="err" x-text="err"></div>
  <?php require __DIR__ . '/admin-program.php'; ?>

  <template x-if="create">
    <form class="vw-card" @submit.prevent="submit($event)">
      <h2>New enrollment</h2>
      <div class="vw-grid">
        <label>Existing Advisor <small>(optional)</small>
          <select x-model="create.advisor_id" @change="pickAdvisor()">
            <option value="">— new Advisor —</option>
            <template x-for="a in unenrolled" :key="a.id"><option :value="a.id" x-text="a.name + ' · ' + a.advisor_code"></option></template>
          </select>
        </label>
        <label x-show="!create.advisor_id">Studio Owner
          <select x-model="create.studio_id" :required="!create.advisor_id">
            <option value="">— choose —</option>
            <template x-for="s in studios" :key="s.id"><option :value="s.id" x-text="s.name"></option></template>
          </select>
        </label>
        <label>Last name (Họ)<input type="text" x-model="create.last_name" required></label>
        <label>First name (Tên)<input type="text" x-model="create.first_name" required></label>
        <label>Date of birth<input type="date" x-model="create.dob" required></label>
        <label>Email<input type="email" x-model="create.email" :disabled="!!create.advisor_id" required></label>
        <label>Phone<input type="text" x-model="create.phone" required></label>
        <label>Contract signing date<input type="date" x-model="create.contract_signed_date" :max="today" required></label>
        <label>Enroll date<input type="date" x-model="create.enroll_date" :max="today" required></label>
        <label>Contract files<input type="file" name="attachments" accept=".pdf,.jpg,.jpeg,.png" multiple required></label>
        <label>Override reason <small>(only if outside the rules)</small><input type="text" x-model="create.reason" maxlength="255"></label>
      </div>
      <p><button class="button button-primary" :disabled="busy">Create enrollment</button> <button type="button" class="button" @click="create=null">Cancel</button></p>
    </form>
  </template>

  <template x-if="edit">
    <div class="vw-card">
      <h2 x-text="'Edit: ' + edit.advisor.name"></h2>
      <p>
        <span class="vw-badge" :class="edit.status" x-text="edit.status"></span>
        <button type="button" class="button" x-show="!ro && edit.status!=='inactive'" @click="setState('inactive')" :disabled="busy">Set inactive</button>
        <button type="button" class="button" x-show="!ro && edit.status==='inactive'" @click="setState('active')" :disabled="busy">Reactivate</button>
        <span class="description">An Advisor can join another program only after this enrollment is inactive.</span>
      </p>
      <p class="description">Name, email, phone and date of birth are edited under Users &amp; Hierarchy.</p>
      <form @submit.prevent="save()">
        <fieldset class="vw-fs" :disabled="ro">
        <div class="vw-grid">
          <label>Enroll date<input type="date" x-model="edit.enroll_date" :max="edit.enroll_date_max" required></label>
          <label>Contract signing date<input type="date" x-model="edit.contract_signed_date" :max="today" required></label>
          <label x-show="edit.welcome_package_status==='not_eligible'">Welcome Package<input type="text" value="Not eligible" disabled></label>
          <label x-show="edit.welcome_package_status!=='not_eligible'">Welcome Package<select x-model="edit.welcome_package_status"><option value="pending">Pending</option><option value="sent">Sent</option></select></label>
          <label>Orientation<select x-model="edit.orientation_completed"><option value="0">Not completed</option><option value="1">Completed</option></select></label>
          <label x-show="!ro">Reason for this change<input type="text" x-model="edit.reason" maxlength="255" :required="!ro"></label>
        </div>
        </fieldset>
        <p><button class="button button-primary" x-show="!ro" :disabled="busy">Save</button> <button type="button" class="button" @click="edit=null">Close</button></p>
      </form>
      <h3>Contract attachments</h3>
      <ul>
        <template x-for="f in edit.attachments" :key="f.id">
          <li><a href="#" @click.prevent="download(edit.id, f)" x-text="f.name"></a><span x-show="!ro"> · <a href="#" class="vw-danger" @click.prevent="removeFile(f)">Delete</a></span></li>
        </template>
      </ul>
      <form @submit.prevent="addFiles($event)" x-show="!ro">
        <input type="file" name="attachments" accept=".pdf,.jpg,.jpeg,.png" multiple required>
        <input type="text" name="reason" placeholder="Reason" maxlength="255" required>
        <button class="button" :disabled="busy">Add files</button>
      </form>
    </div>
  </template>

  <div class="vw-card">
    <div class="vw-toolbar"><input type="search" placeholder="Search Advisor, email, studio…" x-model="search"> <?php \Vorwerk\Portal\Admin\AdminPages::export_button('enrollments'); ?></div>
    <table class="widefat striped">
      <thead><tr><th>Advisor</th><th>Studio</th><th>Enrolled</th><th>Window ends</th><th>TM7</th><th>Welcome Package</th><th>Status</th><th>Files</th><th></th></tr></thead>
      <tbody>
        <template x-for="e in filtered" :key="e.id">
          <tr>
            <td><span x-text="e.advisor.name"></span> <small x-text="e.advisor.advisor_code"></small></td>
            <td x-text="e.studio_name"></td><td x-text="e.enroll_date"></td><td x-text="e.window_end_date"></td>
            <td x-text="e.units"></td><td x-text="e.welcome_package_status.replace('_', ' ')"></td>
            <td><span class="vw-badge" :class="e.status" x-text="e.status"></span></td>
            <td x-text="(e.attachments || []).length"></td>
            <td><a href="#" @click.prevent="open(e)">Open</a></td>
          </tr>
        </template>
        <tr x-show="!filtered.length"><td colspan="9">No enrollments.</td></tr>
      </tbody>
    </table>
  </div>
</div>
