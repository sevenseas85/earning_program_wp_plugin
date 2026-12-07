<?php
defined('ABSPATH') || exit;
?>
<div class="wrap" x-data="vwUsers" x-cloak>
  <h1 class="wp-heading-inline">Users &amp; Hierarchy</h1>
  <button class="page-title-action" x-show="!ro" @click="add()">Add user</button>
  <hr class="wp-header-end">
  <?php if ($readonly) : ?><div class="notice notice-info inline"><p>Read-only access: you can view and export, but not change anything.</p></div><?php endif; ?>

  <div class="vw-ok" x-show="msg" x-text="msg"></div>

  <template x-if="form">
    <div class="vw-card">
      <h2 x-text="form.id ? 'Edit user' : 'New user'"></h2>
      <form @submit.prevent="save()">
        <div class="vw-grid">
          <label>Role
            <select x-model="form.role_type">
              <option value="vw_advisor">Advisor</option><option value="vw_studio_owner">Studio Owner</option><option value="vw_admin">Vorwerk Admin</option><option value="vw_sale_admin">Sale Admin (read-only)</option>
            </select>
          </label>
          <label x-show="form.role_type==='vw_advisor'">Studio
            <select x-model="form.parent_studio_id" :required="form.role_type==='vw_advisor'">
              <option value="">— choose studio —</option>
              <template x-for="s in studios" :key="s.id"><option :value="s.id" :selected="s.id==form.parent_studio_id" x-text="s.name"></option></template>
            </select>
          </label>
          <label>First name (Tên)<input type="text" x-model="form.first_name" required></label>
          <label>Last name (Họ)<input type="text" x-model="form.last_name" required></label>
          <label>Email (OTP destination)<input type="email" x-model="form.email" required></label>
          <label>Phone<input type="text" x-model="form.phone" maxlength="30"></label>
          <label x-show="form.id">Date of birth<input type="date" x-model="form.dob"></label>
          <label x-show="form.id">Reason for this change<input type="text" x-model="form.reason" maxlength="255" :required="!!form.id"></label>
          <label>Code <small>(auto if empty)</small><input type="text" x-model="form.advisor_code" maxlength="50"></label>
          <label x-show="form.id">Status
            <select x-model="form.status"><option value="active">Active</option><option value="inactive">Inactive</option></select>
          </label>
        </div>
        <p class="description" x-show="!form.id">The user receives an email with a link to set their password; every login then requires an emailed code.</p>
        <div class="vw-errs" x-show="err" x-text="err"></div>
        <p>
          <button class="button button-primary" :disabled="busy">Save</button>
          <button type="button" class="button" @click="form=null">Cancel</button>
        </p>
      </form>
    </div>
  </template>

  <div class="vw-card">
    <div class="vw-toolbar">
      <input type="search" placeholder="Search name, email, code…" x-model="filter.search" @keydown.enter.prevent="load()">
      <select x-model="filter.role_type" @change="load()">
        <option value="">All roles</option><option value="vw_studio_owner">Studio Owners</option><option value="vw_advisor">Advisors</option><option value="vw_admin">Admins</option><option value="vw_sale_admin">Sale Admins</option>
      </select>
      <button class="button" @click="load()">Filter</button>
      <?php \Vorwerk\Portal\Admin\AdminPages::export_button('users', false); ?>
    </div>
    <table class="widefat striped">
      <thead><tr><th>Name</th><th>Role</th><th>Studio</th><th>Code</th><th>Email</th><th>Phone</th><th>Status</th><th></th></tr></thead>
      <tbody>
        <template x-for="u in users" :key="u.id">
          <tr>
            <td x-text="u.name"></td><td x-text="u.role_type.replace('vw_','').replace('_',' ')"></td>
            <td x-text="u.role_type==='vw_advisor' ? studioName(u.parent_studio_id) : '—'"></td>
            <td x-text="u.advisor_code"></td><td x-text="u.email"></td><td x-text="u.phone"></td>
            <td><span class="vw-badge" :class="u.status" x-text="u.status"></span></td>
            <td><a href="#" x-show="!ro" @click.prevent="edit(u)">Edit</a></td>
          </tr>
        </template>
        <tr x-show="!users.length"><td colspan="8">No users found.</td></tr>
      </tbody>
    </table>
  </div>
</div>
