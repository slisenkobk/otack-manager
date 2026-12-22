// Builder state for /forms: kind, steps, fields and show conditions. No DOM, no
// imports — the DOM modules call these methods and re-render. The rules mirror
// system/Service/FormDefinition.php, so a save changes nothing the editor shows.

export const OPTION_TYPES = ['select', 'radio', 'checkbox'];
const CONTACTS = { name: 'text', email: 'email', phone: 'phone' };

/** Textarea / option list → trimmed, non-empty, unique. */
export function optionList(value) {
  const lines = Array.isArray(value) ? value : String(value || '').split('\n');
  return [...new Set(lines.map(s => String(s).trim()).filter(Boolean))];
}

function randomKey() {
  const abc = 'abcdefghijklmnopqrstuvwxyz0123456789';
  return 'f_' + Array.from(crypto.getRandomValues(new Uint8Array(6)), n => abc[n % abc.length]).join('');
}

export class FormState {
  /**
   * @param {object} def   {kind, steps|null, fields, reserved[]}
   * @param {object} texts {stepTitle(n), contactTitle, contact: {name, email, phone}}
   */
  constructor(def, texts, keyGen = randomKey) {
    this.texts    = texts;
    this.keyGen   = keyGen;
    this.reserved = def.reserved || [];
    this.uidSeq   = 0;
    this.maxStep  = 0;
    this.fields   = [];
    this.load(def);
  }

  /** (Re)reads a definition. Field uids survive by key, so focus can be restored. */
  load(def) {
    const uids = new Map(this.fields.map(f => [f.key, f.uid]));
    this.kind   = def.kind === 'quiz' ? 'quiz' : 'form';
    this.staged = this.kind === 'quiz' || Array.isArray(def.steps);
    this.stash  = null;
    this.steps  = this.staged ? (def.steps || []).map(s => ({
      id: s.id, title: s.title || '', required: !!s.required, contact: !!s.contact, note: s.note || '',
    })) : [];
    this.steps.forEach(s => this.seeStepId(s.id));

    this.fields = [];
    for (const raw of def.fields || []) {
      const f = {
        uid: uids.get(raw.key) || ++this.uidSeq,
        key: '', type: raw.type || 'text', label: raw.label || '', required: !!raw.required,
        options: optionList(raw.options || []),
      };
      if (raw.step) f.step = raw.step;
      if (raw.show_if) f.show_if = { field: raw.show_if.field, option: raw.show_if.option };
      f.key = raw.key && !this.fields.some(o => o.key === raw.key) ? raw.key : this.newKey();
      this.fields.push(f);
    }
    if (!this.staged) { this.fields.forEach(f => delete f.step); return; }
    if (this.kind === 'quiz') this.ensureContacts();
    const first = this.steps.find(s => !s.contact);
    for (const f of this.fields) {
      if (this.steps.some(s => s.id === f.step)) continue;
      f.step = (first || this.addStep({ required: true })).id;
    }
    this.sortBySteps();
  }

  // ─── keys and lookups ─────────────────────────────────────────────────────

  keyTaken(key, except = null) {
    if (this.reserved.includes(key)) return true;
    if (this.kind === 'quiz' && key in CONTACTS && !(except && this.isContact(except))) return true;
    return this.fields.some(f => f !== except && f.key === key);
  }

  newKey() {
    let key = this.keyGen();
    while (this.keyTaken(key)) key = this.keyGen();
    return key;
  }

  /** Typed key → stored key. Empty keeps the old one; conditions follow the rename. */
  setKey(f, raw) {
    if (this.isContact(f)) return f.key;
    const base = String(raw).trim().toLowerCase().replace(/[^a-z0-9_]+/g, '_');
    if (!base || base === f.key) return f.key;
    let key = base;
    for (let n = 2; this.keyTaken(key, f); n++) key = base + '_' + n;
    this.fields.forEach(o => { if (o.show_if?.field === f.key) o.show_if.field = key; });
    f.key = key;
    return key;
  }

  field(uid) { return this.fields.find(f => f.uid === uid); }
  step(id) { return this.steps.find(s => s.id === id); }
  stepFields(id) { return this.fields.filter(f => f.step === id); }
  contactStep() { return this.steps.find(s => s.contact); }
  isContact(f) { return this.kind === 'quiz' && f.key in CONTACTS && f.step === this.contactStep()?.id; }

  // ─── fields ───────────────────────────────────────────────────────────────

  addField(stepId) {
    const f = { uid: ++this.uidSeq, key: this.newKey(), type: 'text', label: '', required: false, options: [] };
    if (this.staged) f.step = stepId;
    this.fields.push(f);
    this.sortBySteps();
    return f;
  }

  removeField(f) { this.fields = this.fields.filter(o => o !== f); }

  /** Step a field lands in when moved past the edge of its own, or null. */
  neighbourStep(f, dir) {
    if (!this.staged || this.kind === 'quiz' && this.isContact(f)) return null;
    let i = this.steps.findIndex(s => s.id === f.step) + dir;
    while (this.steps[i]?.contact) i += dir;
    return this.steps[i] || null;
  }

  canMove(f, dir) {
    const list = this.staged ? this.stepFields(f.step) : this.fields;
    return !!list[list.indexOf(f) + dir] || !!this.neighbourStep(f, dir);
  }

  moveField(f, dir) {
    const list = this.staged ? this.stepFields(f.step) : this.fields;
    const at = list.indexOf(f) + dir;
    if (list[at]) return this.placeField(f, f.step, at);
    const step = this.neighbourStep(f, dir);
    return !!step && this.placeField(f, step.id, dir < 0 ? this.stepFields(step.id).length : 0);
  }

  /** Puts a field at `index` of a step (of the whole form when it has one page). */
  placeField(f, stepId, index) {
    if (this.staged) {
      if (stepId !== f.step && (this.isContact(f) || this.step(stepId)?.contact)) return false;
      f.step = stepId;
    }
    this.removeField(f);
    const target = this.staged ? this.stepFields(stepId)[index] : this.fields[index];
    let at = target ? this.fields.indexOf(target) : this.fields.length;
    this.fields.splice(at, 0, f);
    this.sortBySteps();
    return true;
  }

  sortBySteps() {
    if (!this.staged) return;
    this.fields = this.steps.flatMap(s => this.stepFields(s.id));
  }

  // ─── conditions ───────────────────────────────────────────────────────────

  /** Questions a field's condition may point at: unconditional choices above, same step. */
  conditionSources(f) {
    if (this.isContact(f)) return [];
    return this.fields.slice(0, this.fields.indexOf(f)).filter(o =>
      OPTION_TYPES.includes(o.type) && !o.show_if && (!this.staged || o.step === f.step));
  }

  /** Drops conditions that stopped being valid; returns the fields that lost one. */
  prune() {
    const reset = [];
    for (const f of this.fields) {
      if (!f.show_if) continue;
      const src = this.conditionSources(f).find(o => o.key === f.show_if.field);
      if (src && src.options.includes(f.show_if.option)) continue;
      delete f.show_if;
      reset.push(f);
    }
    return reset;
  }

  setCondition(f, sourceKey, option) {
    const src = this.conditionSources(f).find(o => o.key === sourceKey);
    if (!src) { delete f.show_if; return; }
    f.show_if = { field: src.key, option: src.options.includes(option) ? option : (src.options[0] ?? '') };
  }

  /**
   * Call when an option list is committed, with the list before the edit. A line
   * replaced in place is a rename and takes the conditions with it.
   */
  renameOptions(f, before) {
    if (before.length !== f.options.length) return;
    before.forEach((old, i) => {
      const next = f.options[i];
      if (old === next || f.options.includes(old) || before.includes(next)) return;
      this.fields.forEach(o => {
        if (o.show_if?.field === f.key && o.show_if.option === old) o.show_if.option = next;
      });
    });
  }

  // ─── steps ────────────────────────────────────────────────────────────────

  seeStepId(id) {
    const n = parseInt(String(id).slice(1), 10);
    if (n > this.maxStep) this.maxStep = n;
  }

  /** New ordinary step, before the contact one. Ids are never handed out twice. */
  addStep(over = {}) {
    const at = this.contactStep() ? this.steps.length - 1 : this.steps.length;
    const step = {
      id: 's' + (++this.maxStep), title: this.texts.stepTitle(at + 1),
      required: false, contact: false, note: '', ...over,
    };
    this.steps.splice(at, 0, step);
    return step;
  }

  removeStep(step) {
    if (step.contact) return;
    this.fields = this.fields.filter(f => f.step !== step.id);
    this.steps = this.steps.filter(s => s !== step);
  }

  canMoveStep(step, dir) {
    const other = this.steps[this.steps.indexOf(step) + dir];
    return !step.contact && !!other && !other.contact;
  }

  moveStep(step, dir) {
    if (!this.canMoveStep(step, dir)) return;
    const i = this.steps.indexOf(step);
    this.steps.splice(i, 1);
    this.steps.splice(i + dir, 0, step);
    this.sortBySteps();
  }

  /** True when going back to one page would throw away a typed title or a note. */
  losesStepTexts() {
    const defaults = new Set([this.texts.contactTitle]);
    for (let n = 1; n <= Math.max(this.maxStep, this.steps.length); n++) defaults.add(this.texts.stepTitle(n));
    return this.steps.some(s => s.note.trim() !== '' || (s.title.trim() !== '' && !defaults.has(s.title.trim())));
  }

  /** The staged switch of a form. Turning it off keeps the steps aside until save. */
  setStaged(on) {
    if (this.kind === 'quiz' || on === this.staged) return;
    if (!on) {
      this.stash = { steps: this.steps, of: new Map(this.fields.map(f => [f.uid, f.step])) };
      this.fields.forEach(f => delete f.step);
      this.steps = [];
      this.staged = false;
      return;
    }
    this.staged = true;
    this.steps = this.stash ? this.stash.steps : [];
    if (!this.steps.length) this.addStep({ required: true });
    let last = this.steps[0].id;
    for (const f of this.fields) {
      const was = this.stash?.of.get(f.uid);
      f.step = this.step(was) ? was : last;
      last = f.step;
    }
    this.stash = null;
    this.sortBySteps();
  }

  setKind(kind) {
    if (kind === this.kind) return;
    if (kind !== 'quiz') {
      this.kind = 'form';
      this.steps.forEach(s => { s.contact = false; });
      return;
    }
    if (!this.staged) this.setStaged(true);
    this.kind = 'quiz';
    this.ensureContacts();
  }

  /** Quiz: a last, required contact step holding name, email and phone. */
  ensureContacts() {
    let contact = this.contactStep();
    if (!contact) {
      const last = this.steps[this.steps.length - 1];
      const own = last ? this.stepFields(last.id) : [];
      contact = own.length && own.every(f => f.key in CONTACTS)
        ? last
        : this.addStep({ title: this.texts.contactTitle });
      contact.contact = true;
    }
    contact.required = true;
    this.steps = [...this.steps.filter(s => s !== contact), contact];

    const emptied = new Set();
    for (const [key, type] of Object.entries(CONTACTS)) {
      let f = this.fields.find(o => o.key === key);
      if (!f) {
        f = {
          uid: ++this.uidSeq, key, type, label: this.texts.contact[key],
          required: key === 'email', options: [], step: contact.id,
        };
        this.fields.push(f);
        continue;
      }
      if (f.step !== contact.id) emptied.add(f.step);
      f.step = contact.id;
      f.type = type;
      f.options = [];
      if (key === 'email') f.required = true;
      delete f.show_if;
    }
    // A step that held nothing but contacts goes, unless it is the only one left.
    this.steps = this.steps.filter(s => s.contact || !emptied.has(s.id)
      || this.stepFields(s.id).length > 0 || this.steps.length <= 2);
    this.sortBySteps();
  }

  // ─── saving ───────────────────────────────────────────────────────────────

  /** The definition part of the save payload. */
  payload() {
    return {
      kind: this.kind,
      steps: this.staged ? this.steps.map(s => ({
        id: s.id, title: s.title.trim(), required: s.required, contact: s.contact, note: s.note.trim(),
      })) : null,
      fields: this.fields.map(f => ({
        key: f.key,
        type: f.type,
        label: f.label.trim(),
        required: f.required,
        options: OPTION_TYPES.includes(f.type) ? f.options : [],
        ...(this.staged ? { step: f.step } : {}),
        ...(f.show_if ? { show_if: { ...f.show_if } } : {}),
      })),
    };
  }

  /** What the server would drop or rewrite, in page order: [{what, id}]. */
  problems() {
    const out = [];
    const check = fields => fields.forEach(f => {
      if (!f.label.trim()) out.push({ what: 'label', id: f.uid });
      if (OPTION_TYPES.includes(f.type) && !f.options.length) out.push({ what: 'options', id: f.uid });
    });
    if (!this.staged) { check(this.fields); return out; }
    for (const s of this.steps) {
      if (!s.title.trim()) out.push({ what: 'stepTitle', id: s.id });
      const own = this.stepFields(s.id);
      check(own);
      if (!own.length) out.push({ what: 'stepEmpty', id: s.id });
    }
    return out;
  }
}
