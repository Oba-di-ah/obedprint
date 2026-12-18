// Shared helpers: auto-escaping HTML templates, formatting, form utilities, toasts, dialogs.
export class Raw { constructor(s) { this.s = s; } toString() { return this.s; } }
export const raw = (s) => new Raw(String(s));
const MAP = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
export const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => MAP[c]);
function render(v) {
  if (v instanceof Raw) return v.s;
  if (Array.isArray(v)) return v.map(render).join('');
  if (v === null || v === undefined || v === false) return '';
  return esc(v);
}
/** Tagged template: every interpolated value is HTML-escaped unless it is a Raw (another html`` result). */
export function html(strings, ...vals) {
  let out = '';
  strings.forEach((s, i) => { out += s + (i < vals.length ? render(vals[i]) : ''); });
  return new Raw(out);
}
export const $ = (sel, root = document) => root.querySelector(sel);
export const $$ = (sel, root = document) => [...root.querySelectorAll(sel)];
export const debounce = (fn, ms = 300) => { let t; return (...a) => { clearTimeout(t); t = setTimeout(() => fn(...a), ms); }; };

let currency = 'D';
export const setCurrency = (c) => { currency = c || ''; };
export function money(v) {
  const n = Number(v);
  const s = Number.isFinite(n) ? n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : '0.00';
  return `${currency ? currency + ' ' : ''}${s}`;
}
export function parseDate(s) { return s ? new Date(String(s).replace(' ', 'T') + 'Z') : null; } // server stores UTC
export const fmtDate = (s) => { const d = parseDate(s); return d ? d.toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' }) : ''; };
export const fmtDateTime = (s) => { const d = parseDate(s); return d ? d.toLocaleString(undefined, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : ''; };
export const fmtBytes = (n) => (n >= 1048576 ? (n / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB');

export const STATUS = {
  pending_review: ['Pending review', 'warn'], confirmed: ['Confirmed', 'info'], processing: ['In progress', 'brand'],
  ready_for_collection: ['Ready for collection', 'ok'], collected: ['Collected', ''], cancelled: ['Cancelled', 'bad'],
};
export const PAYMENT = { unpaid: ['Unpaid', 'warn'], partial: ['Part paid', 'info'], paid: ['Paid', 'ok'] };
export const badge = (map, key) => { const [label, cls] = map[key] || [key, '']; return html`<span class="badge ${cls}">${label}</span>`; };
export const statusBadge = (s) => badge(STATUS, s);
export const paymentBadge = (s) => badge(PAYMENT, s);

export function toast(message, type = '') {
  const box = document.getElementById('toasts');
  const el = document.createElement('div');
  el.className = 'toast ' + type;
  el.textContent = message;
  box.appendChild(el);
  setTimeout(() => el.remove(), 5000);
}

/** Markup for a labelled form control with an accessible error slot. */
export function field({ name, label, type = 'text', value = '', hint = '', required = false, attrs = '', autocomplete = '', textarea = false, options = null }) {
  const id = 'f-' + name;
  const common = `id="${id}" name="${esc(name)}" aria-describedby="err-${id}${hint ? ' hint-' + id : ''}"${required ? ' required' : ''}${autocomplete ? ` autocomplete="${autocomplete}"` : ''} ${attrs}`;
  let control;
  if (options) control = `<select ${common}>${options.map(([v, l]) => `<option value="${esc(v)}"${String(v) === String(value) ? ' selected' : ''}>${esc(l)}</option>`).join('')}</select>`;
  else if (textarea) control = `<textarea ${common}>${esc(value)}</textarea>`;
  else control = `<input type="${type}" value="${esc(value)}" ${common}>`;
  return raw(`<div class="field"><label for="${id}">${esc(label)}${hint ? `<span class="hint" id="hint-${id}">${esc(hint)}</span>` : ''}</label>${control}<p class="field-error" id="err-${id}" role="alert"></p></div>`);
}
export function clearErrors(form) {
  $$('.field-error', form).forEach((e) => { e.textContent = ''; });
  $$('[aria-invalid]', form).forEach((e) => e.removeAttribute('aria-invalid'));
  const g = $('.form-alert', form); if (g) g.remove();
}
export function showErrors(form, err) {
  clearErrors(form);
  const fields = err.fields || {};
  let first = null;
  for (const [name, msg] of Object.entries(fields)) {
    const input = form.elements[name];
    const slot = document.getElementById('err-f-' + name);
    if (slot) { slot.textContent = msg; if (input) { (input.length && input[0] ? input[0] : input).setAttribute?.('aria-invalid', 'true'); first ??= input.length && input[0] ? input[0] : input; } }
  }
  const unmapped = Object.keys(fields).length === 0 || Object.keys(fields).some((n) => !document.getElementById('err-f-' + n));
  if (unmapped || !Object.keys(fields).length) {
    const div = document.createElement('div');
    div.className = 'alert error form-alert'; div.setAttribute('role', 'alert');
    div.textContent = err.message || 'Something went wrong.';
    form.prepend(div);
    div.scrollIntoView({ block: 'nearest' });
  } else first?.focus?.();
}
export function busy(btn, on, label) {
  if (!btn) return;
  if (on) { btn.dataset.label = btn.innerHTML; btn.disabled = true; btn.innerHTML = `<span class="spinner" aria-hidden="true"></span> ${esc(label || 'Please wait')}`; }
  else { btn.disabled = false; if (btn.dataset.label) btn.innerHTML = btn.dataset.label; }
}
export function formData(form) {
  const out = {};
  for (const el of form.elements) {
    if (!el.name || el.disabled || el.type === 'file' || el.type === 'submit' || el.type === 'button') continue;
    if (el.type === 'radio') { if (el.checked) out[el.name] = el.value; continue; }
    if (el.type === 'checkbox') { if (el.name.endsWith('[]')) { const k = el.name.slice(0, -2); out[k] ??= []; if (el.checked) out[k].push(el.value); } else out[el.name] = el.checked; continue; }
    out[el.name] = el.value;
  }
  return out;
}

/** Native <dialog> modal. body: html``; onSubmit(formEl, close) should throw ApiError to show field errors. */
export function openDialog({ title, body, submitLabel = 'Save', danger = false, onSubmit }) {
  const dlg = document.createElement('dialog');
  dlg.setAttribute('aria-labelledby', 'dlg-title');
  dlg.innerHTML = `<form method="dialog" novalidate><div class="dlg-head"><h2 id="dlg-title">${esc(title)}</h2><button type="button" class="btn btn-ghost btn-sm" data-close aria-label="Close dialog">Close</button></div>
    <div class="dlg-body">${render(body)}</div>
    <div class="dlg-foot"><button type="button" class="btn btn-ghost" data-close>Cancel</button><button type="submit" class="btn ${danger ? 'btn-danger' : 'btn-primary'}">${esc(submitLabel)}</button></div></form>`;
  document.body.appendChild(dlg);
  const close = () => { dlg.close(); dlg.remove(); };
  dlg.addEventListener('cancel', (e) => { e.preventDefault(); close(); });
  $$('[data-close]', dlg).forEach((b) => b.addEventListener('click', close));
  const form = $('form', dlg);
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = $('button[type=submit]', form);
    busy(btn, true, 'Saving');
    try { await onSubmit(form, close); } catch (err) { if (err && err.status) showErrors(form, err); else { console.error(err); toast('Unexpected error.', 'error'); } } finally { if (dlg.isConnected) busy(btn, false); }
  });
  dlg.showModal();
  $('input,select,textarea', form)?.focus();
  return dlg;
}
export const checkbox = (name, label, checked = false, value = '1') =>
  raw(`<label class="checkbox-card"><input type="checkbox" name="${esc(name)}" value="${esc(value)}"${checked ? ' checked' : ''}><span>${esc(label)}</span></label>`);
export const choice = (name, value, label, checked = false, disabled = false) =>
  raw(`<label class="choice"><input type="radio" name="${esc(name)}" value="${esc(value)}"${checked ? ' checked' : ''}${disabled ? ' disabled' : ''}><span>${esc(label)}</span></label>`);
export const skeleton = (n = 3) => html`<div class="stack">${Array.from({ length: n }, () => html`<div class="skeleton">&nbsp;</div>`)}</div>`;
export const emptyState = (msg, action = '') => html`<div class="empty"><p>${msg}</p>${action}</div>`;
