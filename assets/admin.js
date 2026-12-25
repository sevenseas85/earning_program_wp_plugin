/* Vorwerk Earning Portal – wp-admin console (Alpine components). */
(function () {
  const cfg = window.VW_ADMIN;

  async function request(method, path, body) {
    const headers = { 'X-WP-Nonce': cfg.nonce, Accept: 'application/json' };
    // Ask for messages in the admin's own language, not the (Vietnamese) site language.
    const url = new URL(cfg.root + path, window.location.href);
    url.searchParams.set('_locale', 'user');
    const isForm = body instanceof FormData;
    if (body && !isForm) headers['Content-Type'] = 'application/json';
    const res = await fetch(url, {
      method, credentials: 'same-origin', headers,
      body: body ? (isForm ? body : JSON.stringify(body)) : undefined,
    });
    if (!res.ok) {
      let data = {};
      try { data = await res.json(); } catch (e) { /* empty */ }
      throw new Error(data.message || 'Request failed (' + res.status + ')');
    }
    return res;
  }
  const api = async (method, path, body) => (await request(method, path, body)).json();

  /** Offer a blob as a file download. */
  const saveBlob = (blob, name) => {
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url; a.download = name; a.click();
    URL.revokeObjectURL(url);
  };

  /** The chosen program, remembered in this browser. */
  const savedProgram = () => {
    let id = '';
    try { id = localStorage.getItem('vw_program') || ''; } catch (e) { /* storage blocked */ }
    return cfg.campaigns.some((c) => String(c.id) === id) ? id : String(cfg.campaignId);
  };

  /** Shared busy / error / success handling. */
  const base = () => ({
    msg: '', err: '', busy: false, today: cfg.today,
    ro: !cfg.canManage, // Sale Admin: view and export only
    programs: cfg.campaigns, campaignId: savedProgram(),
    /** Adds the chosen program to an API path. */
    scoped(path) { return path + (path.includes('?') ? '&' : '?') + 'campaign_id=' + this.campaignId; },
    pickProgram() {
      try { localStorage.setItem('vw_program', this.campaignId); } catch (e) { /* storage blocked */ }
      this.edit = null; this.create = null;
      return this.run(() => this.reload());
    },
    async run(fn, ok = '') {
      this.busy = true; this.msg = ''; this.err = '';
      try { await fn(); this.msg = ok; } catch (e) { this.err = e.message; window.scrollTo({ top: 0, behavior: 'smooth' }); } finally { this.busy = false; }
    },
  });
  /** Merge keeping getters intact (object spread would evaluate them once). */
  const component = (own) => () => Object.defineProperties(base(), Object.getOwnPropertyDescriptors(own()));
  const matches = (term, ...values) => !term || values.join(' ').toLowerCase().includes(term.toLowerCase());

  document.addEventListener('alpine:init', () => {
    // ---------------------------------------------------- campaign & rules
    Alpine.data('vwCampaign', component(() => ({
      form: null, page: null, rules: [], welcomeCount: 0, copy: null,
      async init() { await this.run(() => this.reload()); },
      async reload() { this.form = null; this.rules = []; this.copy = null; this.apply(await api('GET', this.scoped('admin/campaign'))); },
      apply(d) {
        this.form = { ...d.campaign, lock_date: (d.campaign.lock_date || '').slice(0, 10), enroll_open_date: d.campaign.enroll_open_date || '', enroll_close_date: d.campaign.enroll_close_date || '' };
        this.rules = d.rules.map((r) => ({ ...r, saved_active: r.is_active })); // the badge shows what is saved
        this.welcomeCount = d.welcome_count;
        this.page = d.page;
        const c = this.programs.find((x) => x.id === d.campaign.id);
        if (c) { c.name = d.campaign.name; c.status = d.campaign.status; }
      },
      save() { return this.run(async () => this.apply(await api('PATCH', 'admin/campaign', { ...this.form, campaign_id: this.form.id })), 'Campaign saved.'); },
      saveRule(r) { return this.run(async () => this.apply(await api('PATCH', 'admin/rules/' + r.id, r)), 'Rule saved and rewards re-checked.'); },
      /** A welcome rule whose dates miss the program's enrollment period can never give the gift. */
      welcomeOutside(r, program) {
        if (!r || !program || r.metric_basis !== 'enrollment') return false;
        const from = r.fixed_window_start || '', to = r.fixed_window_end || '';
        const open = program.enroll_open_date || '', close = program.enroll_close_date || '';
        return (!!from && !!close && from > close) || (!!to && !!open && to < open) || (!!from && !!to && to < from);
      },
      /** Copy program: start from the shown program's saved values; every rule's dates can be changed before creating. */
      startCopy() {
        const f = this.form;
        this.msg = ''; this.err = '';
        this.copy = {
          source_id: f.id, source_name: f.name, campaign_code: '', name: 'Copy of ' + f.name,
          start_date: f.start_date, end_date: f.end_date, lock_date: f.lock_date,
          enroll_open_date: f.enroll_open_date, enroll_close_date: f.enroll_close_date, reason: '',
          rules: this.rules.map((r) => ({
            source_rule_id: r.id, label: r.rule_label, active: !!r.is_active, metric: r.metric_basis,
            fixed_window_start: r.fixed_window_start || '', fixed_window_end: r.fixed_window_end || '',
          })),
        };
        this.$nextTick(() => { const el = document.getElementById('vw-copy'); if (el) el.scrollIntoView({ behavior: 'smooth' }); });
      },
      createCopy() {
        return this.run(async () => {
          const d = await api('POST', 'admin/campaigns/copy', this.copy);
          this.programs = d.programs;
          this.campaignId = String(d.campaign.id);
          try { localStorage.setItem('vw_program', this.campaignId); } catch (e) { /* storage blocked */ }
          this.copy = null;
          this.apply(d);
          window.scrollTo({ top: 0, behavior: 'smooth' });
        }, 'Program created as Draft. Check each rule, then activate it.');
      },
    })));

    // --------------------------------------------------------- enrollments
    Alpine.data('vwEnrollments', component(() => ({
      list: [], studios: [], unenrolled: [], search: '', create: null, edit: null,
      async init() { await this.run(() => this.load()); },
      reload() { return this.load(); },
      async load() {
        const [list, unenrolled, people] = await Promise.all([
          api('GET', this.scoped('enrollments')),
          this.ro ? [] : api('GET', this.scoped('enrollments/available')),
          api('GET', 'admin/users'),
        ]);
        this.list = list; this.unenrolled = unenrolled; this.studios = people.studios;
      },
      get filtered() { return this.list.filter((e) => matches(this.search, e.advisor.name, e.advisor.email, e.studio_name)); },
      add() {
        this.edit = null; this.msg = ''; this.err = '';
        this.create = { advisor_id: '', studio_id: '', first_name: '', last_name: '', dob: '', email: '', phone: '', contract_signed_date: '', enroll_date: '', reason: '' };
      },
      pickAdvisor() {
        const a = this.unenrolled.find((u) => String(u.id) === String(this.create.advisor_id));
        Object.assign(this.create, a
          ? { first_name: a.first_name, last_name: a.last_name, email: a.email, phone: a.phone, dob: a.dob || '' }
          : { first_name: '', last_name: '', email: '', phone: '', dob: '' });
      },
      submit(ev) {
        return this.run(async () => {
          const data = new FormData();
          Object.entries(this.create).forEach(([k, v]) => { if (v !== '') data.append(k, v); });
          data.append('campaign_id', this.campaignId);
          Array.from(ev.target.querySelector('input[type=file]').files).forEach((f) => data.append('attachments[]', f));
          await api('POST', 'enrollments', data);
          this.create = null;
          await this.load();
        }, 'Enrollment created.');
      },
      open(e) {
        this.create = null; this.msg = ''; this.err = '';
        this.edit = { ...e, orientation_completed: String(e.orientation_completed), reason: '', enroll_date_max: e.enroll_date > this.today ? e.enroll_date : this.today };
        window.scrollTo({ top: 0, behavior: 'smooth' });
      },
      save() {
        return this.run(async () => {
          const e = this.edit;
          await api('PATCH', 'enrollments/' + e.id, {
            enroll_date: e.enroll_date, contract_signed_date: e.contract_signed_date,
            // "Not eligible" is computed, not a value to save.
            welcome_package_status: e.welcome_package_status === 'not_eligible' ? undefined : e.welcome_package_status,
            orientation_completed: Number(e.orientation_completed), reason: e.reason,
          });
          this.edit = null;
          await this.load();
        }, 'Enrollment updated.');
      },
      setState(status) {
        const verb = status === 'inactive' ? 'Set this enrollment inactive? Nothing new can be earned in it.' : 'Reactivate this enrollment?';
        const reason = prompt(verb + ' Give a reason:');
        if (!reason) return;
        return this.run(async () => {
          await api('PATCH', 'enrollments/' + this.edit.id, { status, reason });
          this.edit = null;
          await this.load();
        }, status === 'inactive' ? 'Enrollment set inactive.' : 'Enrollment reactivated.');
      },
      addFiles(ev) {
        const form = ev.target;
        return this.run(async () => {
          const data = new FormData();
          Array.from(form.querySelector('input[type=file]').files).forEach((f) => data.append('attachments[]', f));
          data.append('reason', form.querySelector('input[name=reason]').value);
          const e = await api('POST', 'enrollments/' + this.edit.id + '/attachments', data);
          this.edit.attachments = e.attachments;
          form.reset();
          await this.load();
        }, 'Files added.');
      },
      removeFile(f) {
        const reason = prompt('Delete "' + f.name + '"? Give a reason:');
        if (!reason) return;
        return this.run(async () => {
          await api('DELETE', 'enrollments/' + this.edit.id + '/attachments/' + f.id + '?reason=' + encodeURIComponent(reason));
          this.edit.attachments = this.edit.attachments.filter((x) => x.id !== f.id);
          await this.load();
        }, 'File deleted.');
      },
      download(id, f) {
        return this.run(async () => {
          const res = await request('GET', 'enrollments/' + id + '/attachments/' + f.id);
          saveBlob(await res.blob(), f.name);
        });
      },
    })));

    // --------------------------------------------------------------- sales
    Alpine.data('vwSales', component(() => ({
      list: [], enrollments: [], search: '', edit: null, notice: '',
      form: { advisor_id: '', invoice_date: '', invoice_no: '', serials: '', reason: '' },
      async init() { await this.run(() => this.load()); },
      reload() { return this.load(); },
      async load() { [this.list, this.enrollments] = await Promise.all([api('GET', this.scoped('sales')), api('GET', this.scoped('enrollments'))]); },
      get filtered() { return this.list.filter((s) => matches(this.search, s.serial_no, s.invoice_no, s.advisor_name)); },
      download(id, f) {
        return this.run(async () => {
          const res = await request('GET', 'sales/' + id + '/attachments/' + f.id);
          saveBlob(await res.blob(), f.name);
        });
      },
      add(ev) {
        return this.run(async () => {
          const data = new FormData();
          Object.entries(this.form).forEach(([k, v]) => data.append(k, v));
          data.append('campaign_id', this.campaignId);
          Array.from(ev.target.querySelector('input[type=file]').files).forEach((f) => data.append('attachments[]', f));
          const d = await api('POST', 'sales', data);
          this.form = { advisor_id: '', invoice_date: '', invoice_no: '', serials: '', reason: '' };
          ev.target.reset();
          await this.load();
          this.notice = (d.warnings || []).join(' ');
        }, 'Sales saved.').then(() => { if (this.notice) this.msg += ' ' + this.notice; });
      },
      save() {
        return this.run(async () => {
          const s = this.edit;
          await api('PATCH', 'sales/' + s.id, {
            advisor_id: Number(s.advisor_id), invoice_date: s.invoice_date, invoice_no: s.invoice_no, serial_no: s.serial_no,
            status: s.status, reason: s.reason,
          });
          this.edit = null;
          await this.load();
        }, 'Sale updated.');
      },
    })));

    // ------------------------------------------------------------- rewards
    Alpine.data('vwRewards', component(() => ({
      rows: [], status: '', delivery: '', edit: null,
      async init() { await this.run(() => this.load()); },
      get shown() {
        // "Not delivered" means still owed, so cancelled awards are left out.
        if (this.delivery === 'delivered') return this.rows.filter((a) => a.delivered_at);
        if (this.delivery === 'pending') return this.rows.filter((a) => !a.delivered_at && a.status === 'earned');
        return this.rows;
      },
      get counts() {
        const earned = this.rows.filter((a) => a.status === 'earned');
        const done = earned.filter((a) => a.delivered_at).length;
        return { done, pending: earned.length - done };
      },
      mark(a) {
        this.msg = ''; this.err = '';
        this.edit = { id: a.id, name: a.recipient_name, item: a.item, was: a.delivered_at, delivered_at: a.delivered_at || this.today, note: a.delivery_note, reason: '' };
        window.scrollTo({ top: 0, behavior: 'smooth' });
      },
      saveDelivery(undo = false) {
        const e = this.edit;
        if (undo && !e.reason.trim()) { this.err = 'Give a reason to undo this delivery.'; return; }
        return this.run(async () => {
          await api('PATCH', 'reward-awards/' + e.id + '/delivery', { delivered_at: undo ? '' : e.delivered_at, note: e.note, reason: e.reason });
          this.edit = null;
          await this.load();
        }, undo ? 'Delivery undone.' : 'Delivery saved.');
      },
      reload() { return this.load(); },
      async load() { this.rows = await api('GET', this.scoped('reward-awards?status=' + this.status)); },
      cancel(a) {
        const sent = a.delivered_at ? 'It was already delivered on ' + a.delivered_at + '. ' : '';
        const reason = prompt('Cancel this award for ' + a.recipient_name + '? ' + sent + 'It will not be restored automatically. Give a reason:');
        if (!reason) return;
        return this.run(async () => {
          await api('PATCH', 'reward-awards/' + a.id, { status: 'cancelled', reason });
          await this.load();
        }, 'Award cancelled.');
      },
      exportCsv() {
        const head = ['earned_at', 'recipient_name', 'recipient_code', 'email', 'studio_name', 'item', 'amount_vnd', 'funded_by', 'status', 'delivered_at', 'delivery_note'];
        // A leading =, +, - or @ would run as a formula in a spreadsheet.
        const esc = (v) => { const s = String(v ?? ''); return '"' + (/^[=+\-@\t\r]/.test(s) ? "'" + s : s).replace(/"/g, '""') + '"'; };
        const lines = [head.join(',')].concat(this.shown.map((a) => head.map((k) => esc(a[k])).join(',')));
        saveBlob(new Blob(['﻿' + lines.join('\n')], { type: 'text/csv;charset=utf-8' }),
          'tm7-rewards-' + this.programs.find((c) => String(c.id) === this.campaignId).code + '-' + this.today + '.csv');
      },
    })));

    // ---------------------------------------------------------------- users
    Alpine.data('vwUsers', component(() => ({
      users: [], studios: [], filter: { search: '', role_type: '' }, form: null,
      async init() { await this.run(() => this.load()); },
      async load() {
        const q = '?search=' + encodeURIComponent(this.filter.search) + '&role_type=' + encodeURIComponent(this.filter.role_type);
        const d = await api('GET', 'admin/users' + q);
        this.users = d.users; this.studios = d.studios;
      },
      studioName(id) { const s = this.studios.find((x) => x.id === id); return s ? s.name : '—'; },
      add() { this.err = ''; this.msg = ''; this.form = { id: null, role_type: 'vw_advisor', first_name: '', last_name: '', email: '', phone: '', advisor_code: '', parent_studio_id: '', status: 'active' }; },
      edit(u) { this.err = ''; this.msg = ''; this.form = { ...u, dob: u.dob || '', parent_studio_id: u.parent_studio_id || '', reason: '' }; window.scrollTo({ top: 0, behavior: 'smooth' }); },
      save() {
        return this.run(async () => {
          const f = { ...this.form, parent_studio_id: this.form.parent_studio_id || 0 };
          if (f.id) await api('PATCH', 'admin/users/' + f.id, f); else await api('POST', 'admin/users', f);
          this.form = null;
          await this.load();
        }, 'Saved.');
      },
    })));

    // -------------------------------------------------------- notifications
    Alpine.data('vwNotifications', component(() => ({
      events: [{ key: 'enrollment.new', label: 'New enrollment' }, { key: 'reward.earned', label: 'Reward earned' }],
      settings: null, placeholders: {}, log: [], total: 0, page: 1, perPage: 20,
      async init() { await this.run(async () => { await this.loadSettings(); await this.loadLog(); }); },
      async loadSettings() {
        const d = await api('GET', 'admin/notify');
        this.settings = d.settings; this.placeholders = d.placeholders;
      },
      async loadLog() {
        const d = await api('GET', 'notifications?page=' + this.page + '&per_page=' + this.perPage);
        this.log = d.items; this.total = d.total; this.perPage = d.per_page;
      },
      get pages() { return Math.max(1, Math.ceil(this.total / this.perPage)); },
      go(p) { this.page = Math.min(this.pages, Math.max(1, p)); return this.run(() => this.loadLog()); },
      labelOf(key) { const e = this.events.find((x) => x.key === key); return e ? e.label : key; },
      /** "Send to" holds {studio_email} / {advisor_email}: that person gets a copy. */
      sendsTo(key, code) { return this.settings[key].recipients.toLowerCase().includes(code); },
      addPerson(key, code) { const s = this.settings[key]; s.recipients = (code + '\n' + s.recipients).trim(); },
      save() {
        return this.run(async () => {
          const d = await api('PUT', 'admin/notify', { settings: this.settings });
          this.settings = d.settings;
        }, 'Notification settings saved.');
      },
      test(key) {
        let sentTo = '';
        return this.run(async () => {
          const d = await api('POST', 'admin/notify/test', { event: key, template: this.settings[key] });
          sentTo = d.sent_to.join(', ');
        }, 'Test email sent.').then(() => { if (sentTo && this.msg) this.msg = 'Test email sent to ' + sentTo + '.'; });
      },
      copy(code) {
        try { navigator.clipboard.writeText(code); this.msg = code + ' copied.'; } catch (e) { /* clipboard blocked */ }
      },
    })));

    // ---------------------------------------------------------------- audit
    Alpine.data('vwAudit', () => ({
      items: [], total: 0, page: 1, perPage: 25, search: '', err: '',
      async init() { await this.load(); },
      async load() {
        try {
          const d = await api('GET', 'admin/audit?page=' + this.page + '&per_page=' + this.perPage + '&search=' + encodeURIComponent(this.search));
          this.items = d.items; this.total = d.total; this.perPage = d.per_page;
        } catch (e) { this.err = e.message; }
      },
      get pages() { return Math.max(1, Math.ceil(this.total / this.perPage)); },
      go(p) { this.page = Math.min(this.pages, Math.max(1, p)); this.load(); },
      doSearch() { this.page = 1; this.load(); },
      pretty(v) { if (!v) return ''; try { return JSON.stringify(JSON.parse(v), null, 2); } catch (e) { return v; } },
    }));
  });
})();
