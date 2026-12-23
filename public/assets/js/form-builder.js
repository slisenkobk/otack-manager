// Form builder on /forms/new and /forms/{id}: wires the page, keeps focus over
// re-renders, saves. State lives in form-builder-state.js; cards are drawn by
// form-builder-fields.js and form-builder-steps.js.

import { api, UI } from './ui.js';
import { logSilent, t, withButtonBusy } from './utils.js';
import { FormState } from './form-builder-state.js';
import { fieldCard, fillWhen, makeSortable, plainName, showError } from './form-builder-fields.js';
import { stepCard } from './form-builder-steps.js';
import { showEmbedError, showEmbedList } from './embed-domains.js';

const json = id => {
  try { return JSON.parse(document.getElementById(id)?.textContent || 'null'); } catch { return null; }
};

class FormBuilder {
  constructor(root) {
    this.root    = root;
    this.formId  = root.dataset.formId ? parseInt(root.dataset.formId, 10) : null;
    this.q       = sel => root.querySelector(sel);
    this.list    = this.q('[data-builder-list]');
    this.footerHost = this.q('[data-footer]');

    this.state = new FormState(json('builder-state-definition') || {}, {
      stepTitle: n => t('js.form_builder.step_num').replace(':n', n),
      contactTitle: t('js.form_builder.contact_title'),
      contact: {
        name: t('js.form_builder.contact_name'),
        email: t('js.form_builder.contact_email'),
        phone: t('js.form_builder.contact_phone'),
      },
    });
    this.footer     = json('builder-state-footer') || {};
    this.notes      = new Set(); // fields whose condition was just reset
    this.sortables  = [];
    this.generation = 0;
    this.saving     = false;
    this.baseline   = null;      // taken at the first interaction, after Quill has settled
    this.leaving    = false;
  }

  init() {
    this.applyFooterState();
    this.render();
    this.wireGuard();
    this.wireKind();
    this.wirePublicUrlRow();
    this.wireIntegration();
    this.wireStickyToolbar();
    this.q('[data-action=add-field]').addEventListener('click', () => this.addField());
    this.root.querySelectorAll('[data-action=add-step]').forEach(b => b.addEventListener('click', () => this.addStep()));
    this.q('[data-action=save-form]').addEventListener('click', e => this.save(e.currentTarget));
  }

  // ─── drawing ──────────────────────────────────────────────────────────────

  render() {
    const active = this.list.contains(document.activeElement) ? document.activeElement.dataset.focus : null;
    const scrollY = window.scrollY;
    const { state } = this;
    this.list.className = state.staged ? 'step-list' : 'fields-list';
    this.list.replaceChildren(...(state.staged
      ? state.steps.map((s, i) => stepCard(this, s, i + 1))
      : state.fields.map((f, i) => fieldCard(this, f, i + 1))));
    this.syncChrome();
    makeSortable(this);
    window.scrollTo(0, scrollY);
    if (active) this.focus(active);
  }

  /** Static parts of the page that follow kind and the staged switch. */
  syncChrome() {
    const { kind, staged, fields } = this.state;
    this.root.querySelectorAll('[data-kind]').forEach(b => {
      const on = b.dataset.kind === kind;
      b.classList.toggle('is-active', on);
      b.setAttribute('aria-pressed', String(on));
    });
    this.q('[data-staged]').checked = staged;
    this.root.querySelectorAll('[data-show]').forEach(el => {
      const want = el.dataset.show;
      el.hidden = !(want === 'quiz' ? kind === 'quiz'
        : want === 'form' ? kind === 'form'
        : want === 'staged' ? staged
        : want === 'page' ? !staged
        : !staged && !fields.length); // 'empty'
    });
  }

  focus(key) {
    let el = [...this.list.querySelectorAll('[data-focus]')].find(n => n.dataset.focus === key);
    // A move button that reached the edge is disabled: stay on the same card.
    if (el?.disabled) el = [...el.parentElement.children].find(n => !n.disabled);
    el?.focus({ preventScroll: true });
  }

  refreshWhens() {
    this.list.querySelectorAll('[data-when]').forEach(slot => {
      const f = this.state.field(Number(slot.dataset.when));
      if (f) fillWhen(this, f, slot);
    });
  }

  /** Drops conditions that became invalid and says which. */
  prune() {
    for (const f of this.state.prune()) {
      this.notes.add(f.uid);
      UI.toast(t('js.form_builder.when_reset').replace(':name', () => plainName(f.label) || f.key), 'info');
    }
  }

  /** Scrolls to a freshly added card and focuses its first input. */
  reveal(node) {
    if (!node) return;
    node.scrollIntoView({ behavior: 'smooth', block: 'center' });
    const first = node.querySelector('input');
    first?.focus({ preventScroll: true });
    first?.select(); // a new step carries a default title: typing replaces it
    if (!node.classList.contains('field-card')) return;
    node.classList.add('field-card--flash');
    setTimeout(() => node.classList.remove('field-card--flash'), 1200);
  }

  addField(stepId) {
    const f = this.state.addField(stepId);
    this.render();
    this.reveal(this.list.querySelector('[data-uid="' + f.uid + '"]'));
  }

  addStep() {
    const step = this.state.addStep();
    this.render();
    this.reveal(this.list.querySelector('[data-step-card="' + step.id + '"]'));
  }

  wireKind() {
    this.root.querySelectorAll('[data-kind]').forEach(b => b.addEventListener('click', () => {
      this.state.setKind(b.dataset.kind);
      this.prune();
      this.render();
    }));
    const toggle = this.q('[data-staged]');
    toggle.addEventListener('change', async () => {
      const on = toggle.checked;
      if (!on && this.state.losesStepTexts() && !await UI.confirm(t('js.form_builder.steps_off_confirm'),
        { danger: true, confirmLabel: t('js.form_builder.steps_off_button') })) {
        toggle.checked = true;
        return;
      }
      this.state.setStaged(on);
      this.prune();
      this.render();
    });
  }

  // ─── saving ───────────────────────────────────────────────────────────────

  collect() {
    const value = sel => (this.q(sel)?.value || '').trim();
    const projectId = value('[data-form-project]');
    return {
      title: value('[data-form-title]'),
      locale: value('[data-form-locale]') || 'en',
      description: value('#form-description-hidden'),
      ...this.state.payload(),
      footer: this.collectFooter(),
      project_id: projectId ? parseInt(projectId, 10) : null,
      auto_create_task: !!(this.q('[data-auto-create-task]')?.checked && projectId),
      task_title_template: value('[data-task-title-template]'),
      success_message: value('[data-success-message]'),
      promo_code: value('[data-promo-code]'),
      promo_label: value('[data-promo-label]'),
      embed_domains: value('[data-embed-domains]'),
    };
  }

  /** Marks everything the server would drop; returns true if there was anything. */
  reportProblems() {
    this.root.querySelectorAll('.field__error').forEach(n => n.remove());
    this.root.querySelectorAll('.input--invalid').forEach(n => n.classList.remove('input--invalid'));
    const found = [];
    const title = this.q('[data-form-title]');
    if (!title.value.trim()) found.push([title, t('js.toast.title_required')]);
    const card = uid => this.list.querySelector('[data-uid="' + uid + '"]');
    const step = id => this.list.querySelector('[data-step-card="' + id + '"]');
    for (const { what, id } of this.state.problems()) {
      if (what === 'label') found.push([card(id).querySelector('[data-focus$=":label"]'), t('js.form_builder.error_label')]);
      if (what === 'options') found.push([card(id).querySelector('[data-focus$=":options"]'), t('js.form_builder.error_options')]);
      if (what === 'stepTitle') found.push([step(id).querySelector('.step-card__title'), t('js.form_builder.error_step_title')]);
      if (what === 'stepEmpty') found.push([step(id).querySelector('.step-card__add'), t('js.form_builder.error_step_empty')]);
    }
    if (!found.length) return false;
    found.forEach(([el, message]) => showError(el, message));
    found[0][0].focus();
    found[0][0].scrollIntoView({ block: 'center' });
    return true;
  }

  async save(btn) {
    if (this.saving) return;
    this.prune();
    this.refreshWhens();
    if (this.reportProblems()) return;
    const payload = this.collect();
    if (!payload.fields.length) { UI.toast(t('js.toast.add_one_field'), 'error'); return; }
    const sent = JSON.stringify(payload);
    this.saving = true;
    try {
      await withButtonBusy(btn, async () => {
        const res = await api(this.formId ? '/forms/' + this.formId : '/forms', { method: 'POST', body: sent });
        UI.toast(t('js.toast.form_saved'), 'success');
        if (!this.formId && res?.id) {
          this.leaving = true;
          location.href = '/forms/' + res.id;
          return;
        }
        this.accept(res, sent);
      });
    } catch (e) {
      showEmbedError(this.root, e);
      logSilent(e, 'form-builder.save');
    } finally {
      this.saving = false;
      if (document.activeElement === document.body) btn.focus({ preventScroll: true });
    }
  }

  /** Takes the normalised definition back, unless the user kept typing meanwhile. */
  accept(res, sent) {
    if (JSON.stringify(this.collect()) !== sent) { this.baseline = sent; return; }
    const before = JSON.stringify(this.state.payload());
    this.state.load({ ...res, reserved: this.state.reserved });
    this.q('[data-promo-code]').value = res.promo_code || '';
    this.q('[data-promo-label]').value = res.promo_label || '';
    showEmbedList(this.root, res);
    const hadNotes = this.notes.size > 0;
    this.notes.clear();
    if (JSON.stringify(this.state.payload()) !== before) this.render();
    else if (hadNotes) this.refreshWhens();
    this.baseline = JSON.stringify(this.collect());
  }

  wireGuard() {
    const take = () => { this.baseline ??= JSON.stringify(this.collect()); };
    for (const type of ['pointerdown', 'keydown', 'focusin']) this.root.addEventListener(type, take, true);
    window.addEventListener('beforeunload', e => {
      if (this.leaving || this.baseline === null || JSON.stringify(this.collect()) === this.baseline) return;
      e.preventDefault();
      e.returnValue = '';
    });
  }

  // ─── the rest of the page ─────────────────────────────────────────────────

  applyFooterState() {
    this.footerHost.querySelectorAll('[data-footer-show]').forEach(cb => {
      const k = cb.dataset.footerShow;
      cb.checked = this.footer[k] === true || this.footer[k] === undefined;
    });
    this.footerHost.querySelectorAll('[data-footer-val]').forEach(el => {
      const k = el.dataset.footerVal;
      el.value = (this.footer[k] !== undefined && this.footer[k] !== null) ? String(this.footer[k]) : '';
    });
  }

  collectFooter() {
    const out = {};
    this.footerHost.querySelectorAll('[data-footer-show]').forEach(cb => { out[cb.dataset.footerShow] = !!cb.checked; });
    this.footerHost.querySelectorAll('[data-footer-val]').forEach(el => { out[el.dataset.footerVal] = el.value || ''; });
    return out;
  }

  wirePublicUrlRow() {
    const row = document.querySelector('[data-public-url-row]');
    if (!row) return;
    const id      = row.dataset.formId;
    const urlText = row.querySelector('[data-public-url-text]');
    const urlLink = row.querySelector('[data-public-url]');
    const copyBtn = row.querySelector('[data-action=copy-url]');
    const rotBtn  = row.querySelector('[data-action=rotate-url]');

    if (copyBtn) copyBtn.addEventListener('click', async () => {
      try { await navigator.clipboard.writeText(urlText.textContent.trim()); UI.toast(t('js.toast.link_copied'), 'success'); }
      catch { UI.toast(t('js.toast.copy_failed'), 'error'); }
    });

    if (rotBtn) rotBtn.addEventListener('click', async () => {
      if (!await UI.confirm(t('js.confirm.rotate_public_link'), { danger: true, confirmLabel: t('js.form_builder.rotate_confirm') })) return;
      await withButtonBusy(rotBtn, async () => {
        try {
          const res = await api('/forms/' + id + '/rotate-hash', { method: 'POST' });
          if (res?.url) {
            urlText.textContent = res.url;
            urlLink.href = res.url;
            // Keep the "Open public" toolbar link in sync, if present
            const toolbarOpen = document.querySelector('[data-builder-toolbar] a[href*="/f/"]');
            if (toolbarOpen) toolbarOpen.href = res.url;
          }
          UI.toast(t('js.toast.new_url_generated'), 'success');
        } catch (e) { logSilent(e, 'form-builder.rotateHash'); }
      });
    });
  }

  wireIntegration() {
    const section = this.q('[data-integration]');
    if (!section) return;
    const projectHidden = section.querySelector('[data-form-project]');
    const autoRow      = section.querySelector('[data-auto-task-row]');
    const tplRow       = section.querySelector('[data-task-template-row]');
    const autoCb       = section.querySelector('[data-auto-create-task]');
    if (!projectHidden) return;

    const refresh = () => {
      const hasProject = !!(projectHidden.value && projectHidden.value !== '');
      if (autoRow) autoRow.hidden = !hasProject;
      if (!hasProject && autoCb) autoCb.checked = false;
      const showTpl = hasProject && !!(autoCb && autoCb.checked);
      if (tplRow) tplRow.hidden = !showTpl;
    };

    projectHidden.addEventListener('change', refresh);
    if (autoCb) autoCb.addEventListener('change', refresh);
    refresh();
  }

  wireStickyToolbar() {
    const toolbar = this.q('[data-builder-toolbar]');
    if (!toolbar) return;
    // Toolbar is position:sticky; toggle .is-stuck once its top hits the viewport edge.
    // IntersectionObserver with a sentinel above the toolbar gives reliable detection.
    const sentinel = document.createElement('div');
    sentinel.className = 'builder-sentinel';
    toolbar.parentElement.insertBefore(sentinel, toolbar);
    new IntersectionObserver(([entry]) => {
      toolbar.classList.toggle('is-stuck', !entry.isIntersecting && entry.boundingClientRect.top < 0);
    }, { threshold: 1 }).observe(sentinel);
  }
}

const root = document.querySelector('[data-form-builder]');
if (root) new FormBuilder(root).init();
