/* Vorwerk Earning Portal – Alpine component. Registered before Alpine starts. */
document.addEventListener('alpine:init', () => {
  const blankEnroll = () => ({ campaign_id: '', advisor_id: '', first_name: '', last_name: '', dob: '', email: '', phone: '', contract_signed_date: '', enroll_date: '' });
  const blankSale = () => ({ advisor_id: '', invoice_date: '', invoice_no: '', serials: [''] });

  Alpine.data('vwPortal', () => ({
    cfg: window.VW_PORTAL,
    nonce: window.VW_PORTAL.nonce,

    step: 'login', // login | otp | forgot | reset | app | foreign
    busy: false,
    error: '',
    info: '',
    done: '',

    form: { identifier: '', password: '' },
    otp: '',
    reset: { code: '', next: '', confirm: '' }, // forgot password
    challenge: '',
    emailHint: '',
    expiresLeft: 0,
    resendLeft: 0,
    timer: null,

    me: null,
    today: '',
    tab: 'dashboard',
    viewerId: '',
    studioId: '', // Admin / Sale Admin: the Studio being looked at
    reason: '',   // Admin only: override reason
    campaignId: '', // program being viewed
    available: [],  // own Advisors who may join the program chosen on the enroll form
    live: [],       // enrollments that can take a sale, across programs
    team: [],
    dash: null,
    dashView: '',
    chart: null,
    enrollments: [],
    sales: [],

    enroll: blankEnroll(),
    files: [],
    saleFiles: [],
    review: null,
    sale: blankSale(),
    saleReview: null,
    formErr: '',
    menuOpen: false,
    pw: { current: '', next: '', confirm: '' },

    unread: 0,      // notification badge
    notes: [],      // notifications loaded in the Notifications tab
    notesTotal: 0,
    notesPage: 1,
    poll: null,
    seq: {},        // number of the newest request per kind, see latest()

    // ------------------------------------------------------------ language
    /** Translated text from PHP; %s placeholders are filled in order. */
    t(key, ...args) {
      let i = 0;
      return String(this.cfg.i18n[key] ?? key).replace(/%s/g, () => args[i++] ?? '');
    },
    /** Status codes such as "active" or "voided". */
    st(code) { return this.t('st_' + code); },
    saleState(s) { return s.status === 'valid' && !s.counted ? this.t('not_counted') : this.st(s.status); },
    /** 2026-12-31 -> 31/12/2026 */
    d(iso) { return iso ? String(iso).slice(0, 10).split('-').reverse().join('/') : ''; },

    // ------------------------------------------------------------ plumbing
    async request(method, path, body) {
      const headers = { 'X-WP-Nonce': this.nonce };
      const isForm = body instanceof FormData;
      if (body && !isForm) headers['Content-Type'] = 'application/json';
      const res = await fetch(this.cfg.root + path, {
        method,
        credentials: 'same-origin',
        headers,
        body: body ? (isForm ? body : JSON.stringify(body)) : undefined,
      });
      if (!res.ok) {
        let data = {};
        try { data = await res.json(); } catch (e) { /* empty body */ }
        const err = new Error(data.message || this.t('request_failed', res.status));
        err.status = res.status;
        throw err;
      }
      return res;
    },
    async api(method, path, body) {
      return (await this.request(method, path, body)).json();
    },
    async run(fn, errKey = 'error') {
      this.busy = true;
      this[errKey] = '';
      try { return await fn(); } catch (e) { this[errKey] = e.message; } finally { this.busy = false; }
    },

    /** Result of the newest request of this kind; undefined when a newer one has started meanwhile. */
    async latest(kind, fn) {
      const n = this.seq[kind] = (this.seq[kind] || 0) + 1;
      try {
        const data = await fn();
        return n === this.seq[kind] ? data : undefined;
      } catch (e) {
        if (n === this.seq[kind]) throw e;
      }
    },

    vnd(v) { return new Intl.NumberFormat('vi-VN').format(v || 0) + ' VND'; },
    mmss(s) { s = Math.max(0, s); return String(Math.floor(s / 60)).padStart(2, '0') + ':' + String(s % 60).padStart(2, '0'); },
    get isOwner() { return !!(this.me && this.me.profile && this.me.profile.role_type === 'vw_studio_owner'); },
    /** Vorwerk Admin: may enroll and record sales for any Studio. */
    get isAdmin() { return !!(this.me && this.me.is_admin); },
    /** Admin or Sale Admin (read-only): sees every Studio. */
    get isStaff() { return !!(this.me && this.me.is_staff); },
    /** May enroll and record sales: a Studio Owner, or an Admin who has chosen a Studio. */
    get canWrite() { return this.isOwner || (this.isAdmin && !!this.studioId); },
    /** May see a whole Studio (team view, records): its owner, or staff who have chosen it. */
    get canRead() { return this.isOwner || (this.isStaff && !!this.studioId); },
    get campaigns() { return (this.me && this.me.campaigns) || []; },
    get campaign() { return this.campaigns.find(c => String(c.id) === String(this.campaignId)) || null; },
    /** Query string for the program and, for Admin, the chosen Studio (Studio Owners are scoped by the server). */
    query(extra = {}) {
      const p = new URLSearchParams({ campaign_id: this.campaignId, ...extra });
      if (this.isStaff && this.studioId) p.set('studio_id', this.studioId);
      return '?' + p.toString();
    },
    /** Own Advisors who are active and have a live enrollment. */
    get sellers() { return this.live.filter(e => e.advisor && e.advisor.status === 'active'); },
    /** Advisors who can take a sale in the program being viewed; each program keeps its own sales. */
    get programSellers() { return this.sellers.filter(e => String(e.campaign_id) === String(this.campaignId)); },
    /** Reload who can take a sale; keep the chosen Advisor only if they are in this program too. */
    loadSellers() {
      return this.run(async () => {
        const live = await this.latest('live', () => this.api('GET', 'enrollments' + this.query({ live: 1 })));
        if (!live) return;
        this.live = live;
        this.checkSeller();
      });
    },
    checkSeller() {
      if (!this.programSellers.some(e => String(e.advisor_id) === String(this.sale.advisor_id))) this.sale.advisor_id = '';
    },
    /** Program changed in the sale form: it is the same choice as on the Dashboard and in Records. */
    changeSaleProgram() {
      this.setProgram(this.campaignId);
      this.checkSeller();
      return this.loadSellers();
    },
    get fileNames() { return this.files.map(f => f.name).join(', '); },

    // ----------------------------------------------------------- lifecycle
    init() {
      if (this.cfg.state === 'portal') { this.step = 'app'; this.boot(); }
      else if (this.cfg.state === 'foreign') { this.step = 'foreign'; }
    },

    startTimers() {
      clearInterval(this.timer);
      this.timer = setInterval(() => {
        if (this.expiresLeft > 0) this.expiresLeft--;
        if (this.resendLeft > 0) this.resendLeft--;
      }, 1000);
    },

    // ---------------------------------------------------------- login flow
    submitLogin() {
      return this.run(async () => {
        const d = await this.api('POST', 'auth/login', this.form);
        this.challenge = d.challenge_token;
        this.emailHint = d.email_hint;
        this.expiresLeft = d.expires_in;
        this.resendLeft = d.resend_in;
        this.form.password = '';
        this.otp = '';
        this.step = 'otp';
        this.startTimers();
        this.$nextTick(() => this.$refs.otp && this.$refs.otp.focus());
      });
    },

    submitOtp() {
      return this.run(async () => {
        const d = await this.api('POST', 'auth/verify-otp', { challenge_token: this.challenge, code: this.otp });
        this.nonce = d.nonce;
        clearInterval(this.timer);
        // Reload so the page shows the dashboard and hides the guest-only sections.
        window.location.reload();
      });
    },

    resend() {
      return this.run(async () => {
        const d = await this.api('POST', 'auth/resend-otp', { challenge_token: this.challenge });
        this.expiresLeft = d.expires_in;
        this.resendLeft = d.resend_in;
        this.info = this.t('code_resent');
      });
    },

    // ----------------------------------------------------- forgot password
    openForgot() {
      clearInterval(this.timer);
      this.form.password = '';
      this.error = '';
      this.info = '';
      this.step = 'forgot';
      this.$nextTick(() => this.$refs.forgot && this.$refs.forgot.focus());
    },

    submitForgot() {
      return this.run(async () => {
        const d = await this.api('POST', 'auth/forgot-password', { identifier: this.form.identifier });
        this.challenge = d.challenge_token;
        this.expiresLeft = d.expires_in;
        this.resendLeft = d.resend_in;
        this.reset = { code: '', next: '', confirm: '' };
        this.info = '';
        this.step = 'reset';
        this.startTimers();
        this.$nextTick(() => this.$refs.resetCode && this.$refs.resetCode.focus());
      });
    },

    async submitReset() {
      this.info = '';
      if (this.reset.next.length < 8) { this.error = this.t('pw_short'); return; }
      if (this.reset.next !== this.reset.confirm) { this.error = this.t('pw_mismatch'); return; }
      await this.run(async () => {
        await this.api('POST', 'auth/reset-password', {
          challenge_token: this.challenge, code: this.reset.code, new: this.reset.next, confirm: this.reset.confirm,
        });
        clearInterval(this.timer);
        window.location.reload(); // signed in: show the dashboard
      });
    },

    resendReset() {
      return this.run(async () => {
        const d = await this.api('POST', 'auth/resend-reset', { challenge_token: this.challenge });
        this.expiresLeft = d.expires_in;
        this.resendLeft = d.resend_in;
        this.reset.code = '';
        this.info = this.t('reset_resent');
      });
    },

    backToLogin() {
      clearInterval(this.timer);
      this.reset = { code: '', next: '', confirm: '' };
      this.step = 'login';
      this.error = '';
      this.info = '';
    },

    async changePassword() {
      this.formErr = '';
      this.done = '';
      if (this.pw.next.length < 8) { this.formErr = this.t('pw_short'); return; }
      if (this.pw.next !== this.pw.confirm) { this.formErr = this.t('pw_mismatch'); return; }
      await this.run(async () => {
        const d = await this.api('POST', 'auth/change-password', { current: this.pw.current, new: this.pw.next, confirm: this.pw.confirm });
        if (d.nonce) this.nonce = d.nonce;
        this.pw = { current: '', next: '', confirm: '' };
        this.done = this.t('pw_changed');
      }, 'formErr');
    },

    async logout() {
      try { await this.api('POST', 'auth/logout'); } catch (e) { /* ignore */ }
      window.location.reload();
    },

    // ----------------------------------------------------------- app state
    async boot() {
      await this.run(async () => {
        this.me = await this.api('GET', 'portal/me');
        this.today = this.me.today;
        this.campaignId = this.me.campaign ? String(this.me.campaign.id) : '';
        await this.fetchDashboard();
      });
      this.refreshUnread();
      // Keep the bell current while the page is open (only when the tab is visible).
      this.poll = setInterval(() => { if (!document.hidden) this.refreshUnread(); }, 60000);
    },

    async fetchDashboard() {
      const none = this.isStaff && !this.studioId;
      const q = this.query(this.viewerId ? { advisor_id: this.viewerId } : {});
      const dash = await this.latest('dash', async () => (none ? null : this.api('GET', 'dashboard' + q)));
      if (dash === undefined) return;
      this.showDash(dash);
      if (!dash) return;
      if (this.dash.view === 'studio') this.team = this.dash.advisors;
      setTimeout(() => this.drawChart(), 60); // wait for x-if templates to render the canvas
    },
    loadDashboard() { return this.run(() => this.fetchDashboard()); },
    /** View another program: drop the figures of the previous one. */
    /** Without figures the boxes are hidden by dashView; the old object stays, as Alpine may still read it once. */
    showDash(dash) {
      this.dashView = dash ? dash.view : '';
      if (dash) this.dash = dash;
    },
    setProgram(id) {
      this.campaignId = String(id);
      this.showDash(null);
      this.enrollments = [];
      this.sales = [];
    },
    changeProgram() {
      this.setProgram(this.campaignId);
      return this.openTab(['records', 'info'].includes(this.tab) ? this.tab : 'dashboard');
    },

    /** Switching Studio discards everything loaded or half-typed for the previous one. */
    changeStudio() {
      this.viewerId = '';
      this.team = [];
      this.showDash(null);
      this.enrollments = [];
      this.live = [];
      this.available = [];
      this.sales = [];
      this.enroll = blankEnroll();
      this.files = [];
      this.sale = blankSale();
      this.reason = '';
      if (this.$refs.enrollForm) this.$refs.enrollForm.reset();
      this.clearSaleFiles();
      return this.openTab('dashboard');
    },

    async openTab(t) {
      this.tab = t;
      this.menuOpen = false;
      if (t !== 'password') this.pw = { current: '', next: '', confirm: '' };
      this.done = '';
      this.error = '';
      this.formErr = '';
      this.review = null;
      this.saleReview = null;
      if (t === 'dashboard') await this.loadDashboard();
      if (t === 'sale') await this.loadSellers();
      if (t === 'records') {
        await this.run(async () => {
          const q = this.query();
          const rows = await this.latest('records', () => Promise.all([this.api('GET', 'enrollments' + q), this.api('GET', 'sales' + q)]));
          if (rows) [this.enrollments, this.sales] = rows;
        });
      }
      if (t === 'enroll') {
        if (!this.enroll.campaign_id) this.enroll.campaign_id = this.campaignId;
        await this.loadAvailable();
      }
      if (t === 'notifications') await this.loadNotes(false);
    },

    // --------------------------------------------------------- notifications
    async refreshUnread() {
      try { this.unread = (await this.api('GET', 'notifications?count_only=1')).unread; } catch (e) { /* keep the old count */ }
    },
    /** Load the first (or next) page; what was unread is shown as new and then marked read. */
    loadNotes(more) {
      return this.run(async () => {
        this.notesPage = more ? this.notesPage + 1 : 1;
        const d = await this.api('GET', 'notifications?per_page=20&page=' + this.notesPage);
        const items = d.items.map(n => ({ ...n, fresh: !n.read }));
        this.notes = more ? this.notes.concat(items) : items;
        this.notesTotal = d.total;
        this.unread = d.unread;
        const ids = items.filter(n => n.fresh).map(n => n.id);
        if (ids.length) this.unread = (await this.api('POST', 'notifications/read', { ids })).unread;
      });
    },
    markAllRead() {
      return this.run(async () => {
        this.unread = (await this.api('POST', 'notifications/read', { all: true })).unread;
        this.notes.forEach(n => { n.fresh = false; });
      });
    },
    /** 2026-12-07 14:05:00 -> 07/12/2026 14:05 */
    when(dt) { return dt ? this.d(dt) + ' ' + String(dt).slice(11, 16) : ''; },

    // ------------------------------------------------------ returning Advisor
    loadAvailable() {
      return this.run(async () => {
        this.available = await this.api('GET', 'enrollments/available' + this.query({ campaign_id: this.enroll.campaign_id }));
        if (this.enroll.advisor_id && !this.picked) this.pickAdvisor('');
      }, 'formErr');
    },
    get picked() { return this.available.find(a => String(a.id) === String(this.enroll.advisor_id)) || null; },
    pickAdvisor(id) {
      this.enroll.advisor_id = id;
      const a = this.picked;
      ['first_name', 'last_name', 'dob', 'email', 'phone'].forEach(k => { this.enroll[k] = a ? (a[k] || '') : ''; });
    },
    /** A Studio Owner cannot change what is already on an existing profile. */
    locked(field) { return !!this.picked && (field === 'email' || (!this.isAdmin && !!this.picked[field])); },
    get enrollProgram() { return this.campaigns.find(c => String(c.id) === String(this.enroll.campaign_id)) || null; },
    /** Enroll date limits for a program with a strict period. */
    get enrollMin() {
      const c = this.enrollProgram;
      let min = c && c.enroll_period_strict ? c.enroll_open_date : '';
      // Studio Owners may go back at most N days (Admin is not limited).
      if (c && c.enroll_backdate_days !== null && c.enroll_backdate_days !== undefined && !this.isAdmin) {
        const d = new Date(this.today + 'T00:00:00Z');
        d.setUTCDate(d.getUTCDate() - Number(c.enroll_backdate_days));
        const back = d.toISOString().slice(0, 10);
        if (back > min) min = back;
      }
      return min;
    },
    /** A program whose enrollment period has not started yet: no enroll date can be picked. */
    get enrollNotOpen() {
      const c = this.enrollProgram;
      return c && c.enroll_period_strict && c.enroll_open_date > this.today ? this.t('enroll_opens', this.d(c.enroll_open_date)) : '';
    },
    /** Past the program's enrollment expiry: a Studio Owner cannot enroll any more (Admin can). */
    get enrollClosed() {
      const c = this.enrollProgram;
      return !this.isAdmin && c && c.enroll_period_strict && c.enroll_close_date && c.enroll_close_date < this.today ? this.t('enroll_closed', this.d(c.enroll_close_date)) : '';
    },
    get enrollMax() {
      const c = this.enrollProgram;
      return c && c.enroll_period_strict && c.enroll_close_date < this.today ? c.enroll_close_date : this.today;
    },

    drawChart() {
      if (this.chart) { this.chart.destroy(); this.chart = null; }
      const el = this.$root.querySelector('canvas');
      if (!el || !window.Chart || !this.dash || this.dash.view !== 'studio') return;
      const rows = this.dash.advisors.filter(r => r.units > 0).slice(0, 15);
      if (!rows.length) return;
      this.chart = new Chart(el, {
        type: 'bar',
        data: {
          labels: rows.map(r => r.name),
          datasets: [{ label: this.t('chart_label'), data: rows.map(r => r.units), backgroundColor: getComputedStyle(document.documentElement).getPropertyValue('--color-brand').trim() }],
        },
        options: { indexAxis: 'y', responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { x: { beginAtZero: true, ticks: { precision: 0 } } } },
      });
    },

    ruleStatus(l) {
      if (l.status === 'achieved') return this.t('achieved') + (l.achieved_on ? ' · ' + this.d(l.achieved_on) : '');
      if (l.status === 'in_progress') return this.t('to_go', l.remaining, l.days_left);
      if (l.status === 'expired') return this.t('window_closed');
      if (l.status === 'closed') return this.t('st_closed');
      return this.st(l.status);
    },
    hasVoucher(v) { return this.dash.awards.some(a => a.category === v.category); },

    // ------------------------------------------------------------ enrollment
    pickFiles(e) { this.files = this.checkFiles(e); },
    /** Same limits as the server: 5 files, 20 MB each. */
    checkFiles(e) {
      const files = Array.from(e.target.files || []);
      this.formErr = '';
      if (files.length > 5) this.formErr = this.t('max_files');
      else if (files.some(f => f.size > 20 * 1024 * 1024)) this.formErr = this.t('max_size');
      return files;
    },
    enrollData(dryRun) {
      const data = new FormData();
      Object.entries(this.enroll).forEach(([k, v]) => data.append(k, v));
      this.files.forEach(f => data.append('attachments[]', f));
      if (this.isAdmin) {
        data.append('studio_id', this.studioId);
        data.append('reason', this.reason);
      }
      if (dryRun) data.append('dry_run', '1');
      return data;
    },
    reviewEnrollment() {
      this.done = '';
      return this.run(async () => {
        this.review = await this.api('POST', 'enrollments', this.enrollData(true));
      }, 'formErr');
    },
    submitEnrollment() {
      return this.run(async () => {
        const returning = !!this.enroll.advisor_id;
        const e = await this.api('POST', 'enrollments', this.enrollData(false));
        this.setProgram(e.campaign_id);
        this.viewerId = '';
        this.enroll = blankEnroll();
        this.enroll.campaign_id = this.campaignId;
        this.available = this.available.filter(a => a.id !== e.advisor_id);
        this.reason = '';
        this.files = [];
        this.$refs.enrollForm.reset();
        this.review = null;
        this.done = this.t(returning ? 'enrolled_again' : 'enrolled_done', e.advisor.name);
        await this.fetchDashboard();
        window.scrollTo({ top: 0, behavior: 'smooth' });
      }, 'formErr');
    },

    // ----------------------------------------------------------------- sales
    pickSaleFiles(e) { this.saleFiles = this.checkFiles(e); },
    /** Not form.reset(): that would also put the shared program back to the first one. */
    clearSaleFiles() {
      this.saleFiles = [];
      if (this.$refs.saleFiles) this.$refs.saleFiles.value = '';
    },
    saleData(dryRun) {
      const data = new FormData();
      data.append('campaign_id', this.campaignId);
      ['advisor_id', 'invoice_date', 'invoice_no'].forEach(k => data.append(k, this.sale[k]));
      this.sale.serials.forEach(s => data.append('serials[]', s));
      this.saleFiles.forEach(f => data.append('attachments[]', f));
      data.append('reason', this.reason);
      if (dryRun) data.append('dry_run', '1');
      return data;
    },
    reviewSale() {
      this.done = '';
      return this.run(async () => {
        this.saleReview = await this.api('POST', 'sales', this.saleData(true));
      }, 'formErr');
    },
    submitSale() {
      return this.run(async () => {
        const d = await this.api('POST', 'sales', this.saleData(false));
        this.sale = blankSale();
        this.clearSaleFiles();
        this.reason = '';
        this.saleReview = null;
        this.done = this.t('sales_saved', d.created);
        await this.fetchDashboard();
      }, 'formErr');
    },

    /** Downloads need the REST nonce, so fetch as a blob. */
    download(path, file) {
      return this.run(async () => {
        const res = await this.request('GET', path);
        const url = URL.createObjectURL(await res.blob());
        const a = document.createElement('a');
        a.href = url;
        a.download = file.name;
        a.click();
        URL.revokeObjectURL(url);
      });
    },
  }));
});
