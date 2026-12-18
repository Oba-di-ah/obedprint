import { api, ApiError, downloadFile } from '../api.js';
import { state, setUser } from '../store.js';
import { html, money, esc, field, busy, showErrors, clearErrors, formData, toast, fmtDate, fmtDateTime, fmtBytes, statusBadge, paymentBadge, STATUS, PAYMENT, openDialog, debounce, $, $$ } from '../lib.js';
import { navigate } from '../main.js';
import { progressBar, itemsTable, historyList, priceChanges } from './shared.js';

const NAV = [['/admin', 'Dashboard'], ['/admin/orders', 'Orders'], ['/admin/services', 'Services & pricing'], ['/admin/products', 'Stationery & stock'], ['/admin/reports', 'Reports'], ['/admin/settings', 'Settings']];
const TRANSITIONS = { pending_review: ['confirmed', 'cancelled'], confirmed: ['processing', 'ready_for_collection', 'cancelled'], processing: ['ready_for_collection', 'cancelled'], ready_for_collection: ['collected', 'processing', 'cancelled'], collected: [], cancelled: [] };

/** Admin page frame (sidebar + content). */
export function shell(root, active, inner) {
  root.innerHTML = html`<div class="container admin-shell"><nav class="side" aria-label="Administration"><p class="who">Signed in as<br><strong>${state.user.full_name}</strong></p>
    ${NAV.map(([h, l]) => html`<a href="#${h}"${h === active ? ' aria-current="page"' : ''}>${l}</a>`)}</nav><section>${inner}</section></div>`.s;
  return $('section', root);
}

export async function renderAdminLogin(root, { user }) {
  if (user?.type === 'admin') return navigate('/admin');
  root.innerHTML = html`<div class="container section"><div class="card form-card"><p class="eyebrow">Staff only</p><h1>Administrator login</h1>
    <form id="alogin" novalidate>${field({ name: 'email', label: 'Email', type: 'email', required: true, autocomplete: 'username' })}${field({ name: 'password', label: 'Password', type: 'password', required: true, autocomplete: 'current-password' })}
    <button class="btn btn-dark btn-block" type="submit">Log in</button></form></div></div>`.s;
  const f = $('#alogin', root);
  f.addEventListener('submit', async (e) => {
    e.preventDefault(); clearErrors(f); const b = $('button[type=submit]', f); busy(b, true, 'Logging in');
    try { const r = await api.post('/auth/admin-login', formData(f)); setUser(r.user); navigate('/admin'); }
    catch (err) { if (err instanceof ApiError) showErrors(f, err); else throw err; } finally { busy(b, false); }
  });
}

export async function renderDashboard(root) {
  const d = await api.get('/admin/dashboard');
  const c = d.counts;
  const sec = shell(root, '/admin', html`<h1>Dashboard</h1>
    <div class="grid grid-4"><div class="stat"><span class="n">${c.pending_review}</span><span class="l">Awaiting review</span></div><div class="stat"><span class="n">${c.processing + c.confirmed}</span><span class="l">Confirmed / in progress</span></div>
      <div class="stat"><span class="n">${c.ready_for_collection}</span><span class="l">Ready for collection</span></div><div class="stat"><span class="n">${d.orders_today}</span><span class="l">Orders today</span></div></div>
    <p class="muted">Payments recorded this month: <strong>${money(d.payments_this_month)}</strong></p>
    <div class="row between"><h2>Orders awaiting review</h2><a href="#/admin/orders?status=pending_review">View all</a></div>
    ${d.pending.length ? html`<div class="table-wrap"><table><thead><tr><th>Reference</th><th>Customer</th><th>Type</th><th>Placed</th><th class="num">Total</th></tr></thead><tbody>
      ${d.pending.map((o) => html`<tr><td><a href="#/admin/orders/${encodeURIComponent(o.order_ref)}"><strong>${o.order_ref}</strong></a></td><td>${o.full_name}</td><td>${o.order_type === 'print' ? 'Printing' : 'Stationery'}</td><td>${fmtDateTime(o.order_date)}</td><td class="num">${money(o.final_total ?? o.estimated_total)}</td></tr>`)}</tbody></table></div>` : html`<div class="card empty">No orders are waiting for review.</div>`}
    <h2>Low stock</h2>
    ${d.low_stock.length ? html`<div class="table-wrap"><table><thead><tr><th>Product</th><th>SKU</th><th class="num">In stock</th><th class="num">Alert level</th></tr></thead><tbody>${d.low_stock.map((p) => html`<tr><td>${p.product_name}</td><td>${p.sku || ''}</td><td class="num"><span class="badge ${p.stock_qty <= 0 ? 'bad' : 'warn'}">${p.stock_qty}</span></td><td class="num">${p.low_stock_threshold}</td></tr>`)}</tbody></table></div>` : html`<div class="card empty">No products are below their alert level.</div>`}`);
}

export async function renderOrders(root, { query }) {
  const state_ = { status: query.status || '', type: '', payment_status: '', q: '', from: '', to: '', page: 1 };
  const sec = shell(root, '/admin/orders', html`<h1>Orders</h1>
    <form class="filters" id="of" novalidate>
      <div class="field"><label for="s">Status</label><select id="s" name="status"><option value="">All</option>${Object.entries(STATUS).map(([k, [l]]) => html`<option value="${k}"${k === state_.status ? ' selected' : ''}>${l}</option>`)}</select></div>
      <div class="field"><label for="t">Type</label><select id="t" name="type"><option value="">All</option><option value="print">Printing</option><option value="stationery">Stationery</option></select></div>
      <div class="field"><label for="ps">Payment</label><select id="ps" name="payment_status"><option value="">All</option>${Object.entries(PAYMENT).map(([k, [l]]) => html`<option value="${k}">${l}</option>`)}</select></div>
      <div class="field"><label for="q">Search</label><input id="q" name="q" type="search" placeholder="Reference, name or phone" autocomplete="off"></div>
      <div class="field"><label for="from">From</label><input id="from" name="from" type="date"></div>
      <div class="field"><label for="to">To</label><input id="to" name="to" type="date"></div>
    </form><div id="list" aria-live="polite"></div>`);
  const list = $('#list', sec); const form = $('#of', sec);
  async function load() {
    Object.assign(state_, formData(form));
    list.setAttribute('aria-busy', 'true');
    try {
      const r = await api.get('/admin/orders', state_);
      const pages = Math.max(1, Math.ceil(r.total / r.per_page));
      list.innerHTML = r.rows.length ? html`<div class="table-wrap"><table><caption class="sr-only">Orders</caption><thead><tr><th>Reference</th><th>Customer</th><th>Type</th><th>Placed</th><th>Status</th><th>Payment</th><th class="num">Total</th></tr></thead><tbody>
        ${r.rows.map((o) => html`<tr><td><a href="#/admin/orders/${encodeURIComponent(o.order_ref)}"><strong>${o.order_ref}</strong></a></td><td>${o.customer_name}<br><span class="muted small">${o.contact_phone}</span></td><td>${o.order_type === 'print' ? 'Printing' : 'Stationery'}</td><td>${fmtDate(o.order_date)}</td><td>${statusBadge(o.status)}</td><td>${paymentBadge(o.payment_status)}</td><td class="num">${money(o.final_total ?? o.estimated_total)}</td></tr>`)}</tbody></table></div>
        <div class="pager"><span class="muted small">${r.total} order${r.total === 1 ? '' : 's'} &middot; page ${r.page} of ${pages}</span><button class="btn btn-outline btn-sm" id="prev"${r.page <= 1 ? ' disabled' : ''}>Previous</button><button class="btn btn-outline btn-sm" id="next"${r.page >= pages ? ' disabled' : ''}>Next</button></div>`.s
        : '<div class="card empty">No orders match these filters.</div>';
      $('#prev', list)?.addEventListener('click', () => { state_.page--; load(); });
      $('#next', list)?.addEventListener('click', () => { state_.page++; load(); });
    } catch (e) { list.innerHTML = `<div class="alert error">${esc(e.message)}</div>`; }
    list.removeAttribute('aria-busy');
  }
  const reload = () => { state_.page = 1; load(); };
  form.addEventListener('submit', (e) => e.preventDefault());
  form.addEventListener('change', reload); $('#q', form).addEventListener('input', debounce(reload, 350));
  await load();
}

export async function renderOrder(root, { params }) {
  const [o, settings] = await Promise.all([api.get('/admin/orders/' + encodeURIComponent(params.ref)), api.get('/admin/settings')]);
  const methods = (settings.settings.find((s) => s.key === 'payment_methods')?.value || 'Cash').split(',').map((m) => m.trim()).filter(Boolean);
  const next = TRANSITIONS[o.status];
  const total = o.final_total ?? o.estimated_total;
  const sec = shell(root, '/admin/orders', html`<p><a href="#/admin/orders">&larr; All orders</a></p>
    <div class="row between"><div><p class="eyebrow">${o.order_type === 'print' ? 'Printing order' : 'Stationery order'}</p><h1>${o.order_ref}</h1><p class="muted">Placed ${fmtDateTime(o.order_date)}</p></div><div class="row">${statusBadge(o.status)} ${paymentBadge(o.payment_status)}</div></div>
    ${progressBar(o.status)}${priceChanges(o)}
    <div class="grid grid-2"><div class="card"><h2>Customer</h2><dl class="kv"><dt>Name</dt><dd>${o.customer.full_name}</dd><dt>Account phone</dt><dd>${o.customer.phone}</dd><dt>Contact phone</dt><dd>${o.contact_phone}</dd><dt>Email</dt><dd>${o.customer.email || 'Not provided'}</dd></dl>${o.customer_note ? html`<p><strong>Customer note:</strong> ${o.customer_note}</p>` : ''}</div>
    <div class="card"><h2>Money</h2><dl class="kv"><dt>Estimated</dt><dd>${money(o.estimated_total)}</dd><dt>Final</dt><dd>${o.final_total !== null ? money(o.final_total) : 'Not set'}</dd><dt>Paid</dt><dd>${money(o.amount_paid)}</dd><dt>Balance</dt><dd>${money(o.balance)}</dd></dl>${o.order_type === 'stationery' ? html`<p class="small muted">Stock ${o.stock_committed ? 'has been deducted for this order.' : 'has not been deducted yet.'}</p>` : ''}</div></div>
    <div class="card stack"><h2>Items</h2>${itemsTable(o)}</div>
    ${o.files.length ? html`<div class="card stack"><h2>Customer documents</h2><p class="muted small">Files are private. Downloads are limited to signed-in staff and recorded in the server log.</p>${o.files.map((f) => html`<div class="row between"><span>${f.original_name} <span class="muted small">(${fmtBytes(f.file_size)})</span></span><button class="btn btn-outline btn-sm" data-file="${f.upload_id}" data-name="${f.original_name}">Download</button></div>`)}</div>` : ''}
    <div class="grid grid-2">
      <div class="card"><h2>Update status</h2>${next.length ? html`<form id="status" novalidate><div class="field"><label for="f-status">New status</label><select id="f-status" name="status" aria-describedby="err-f-status">${next.map((s) => html`<option value="${s}">${STATUS[s][0]}</option>`)}</select><p class="field-error" id="err-f-status" role="alert"></p></div>
        ${field({ name: 'note', label: 'Note (required when cancelling)', textarea: true, attrs: 'maxlength="500"' })}<button class="btn btn-primary" type="submit">Update status</button></form>` : html`<p class="muted">This order is ${STATUS[o.status][0].toLowerCase()} and can no longer change.</p>`}</div>
      <div class="card"><h2>Record payment</h2>${o.status === 'cancelled' ? html`<p class="muted">Payments cannot be recorded on cancelled orders.</p>` : Number(o.balance) <= 0 ? html`<p class="alert ok">This order is fully paid.</p>` : html`<form id="pay" novalidate>
        ${field({ name: 'amount', label: `Amount received (balance ${money(o.balance)})`, type: 'text', required: true, attrs: 'inputmode="decimal"' })}
        ${field({ name: 'method', label: 'Method', options: methods.map((m) => [m, m]) })}${field({ name: 'note', label: 'Note (optional)' })}<button class="btn btn-primary" type="submit">Record payment</button></form>`}</div></div>
    ${!['collected', 'cancelled'].includes(o.status) ? html`<div class="card"><h2>Adjust final price</h2><p class="muted small">Use this if the final price differs from the estimate (for example after checking the document). The customer will see the change and your reason.</p>
      <form id="final" novalidate class="two-col">${field({ name: 'final_total', label: 'Final total', value: total, required: true, attrs: 'inputmode="decimal"' })}${field({ name: 'reason', label: 'Reason', required: true })}<div><button class="btn btn-outline" type="submit">Save final price</button></div></form></div>` : ''}
    <div class="grid grid-2"><div class="card"><h2>Payments recorded</h2>${o.payments.length ? html`<ul class="plain">${o.payments.map((p) => html`<li>${money(p.amount)} by ${p.method} <span class="muted small">${fmtDateTime(p.paid_at)}${p.received_by ? ` (${p.received_by})` : ''}</span>${p.note ? html`<br><span class="small">${p.note}</span>` : ''}</li>`)}</ul>` : html`<p class="muted">No payments yet.</p>`}</div>
    <div class="card"><h2>History</h2>${historyList(o, true)}</div></div>`);

  $$('[data-file]', sec).forEach((b) => b.addEventListener('click', async () => { busy(b, true, 'Downloading'); try { await downloadFile(`/admin/orders/${encodeURIComponent(o.order_ref)}/files/${b.dataset.file}`, b.dataset.name); } catch (e) { toast(e.message, 'error'); } finally { busy(b, false); } }));
  const act = (sel, fn, ok) => { const f = $(sel, sec); if (!f) return; f.addEventListener('submit', async (e) => { e.preventDefault(); clearErrors(f); const b = $('button[type=submit]', f); busy(b, true, 'Saving');
    try { await fn(formData(f)); toast(ok, 'ok'); await renderOrder(root, { params }); } catch (err) { if (err instanceof ApiError) { showErrors(f, err); busy(b, false); } else throw err; } }); };
  const ref = encodeURIComponent(o.order_ref);
  act('#status', (v) => api.post(`/admin/orders/${ref}/status`, v), 'Status updated.');
  act('#pay', (v) => api.post(`/admin/orders/${ref}/payments`, v), 'Payment recorded.');
  act('#final', (v) => api.post(`/admin/orders/${ref}/final-total`, v), 'Final price saved.');
}

export async function renderReports(root) {
  const today = new Date().toISOString().slice(0, 10);
  const start = new Date(Date.now() - 29 * 864e5).toISOString().slice(0, 10);
  const sec = shell(root, '/admin/reports', html`<div class="row between"><h1>Reports</h1><button class="btn btn-outline btn-sm" id="print">Print</button></div>
    <form class="filters" id="rf" novalidate>${field({ name: 'from', label: 'From', type: 'date', value: start })}${field({ name: 'to', label: 'To', type: 'date', value: today })}<div class="field"><button class="btn btn-primary" type="submit">Update report</button></div></form><div id="rep" aria-live="polite"></div>`);
  const rf = $('#rf', sec); const out = $('#rep', sec);
  async function load() {
    clearErrors(rf);
    try {
      const r = await api.get('/admin/reports', { from: rf.elements.from.value, to: rf.elements.to.value });
      out.innerHTML = html`<div class="grid grid-4"><div class="stat"><span class="n">${r.orders_total}</span><span class="l">Orders placed</span></div><div class="stat"><span class="n">${money(r.order_value_excl_cancelled)}</span><span class="l">Order value (excl. cancelled)</span></div>
        <div class="stat"><span class="n">${money(r.payments_received)}</span><span class="l">Payments received (${r.payments_count})</span></div><div class="stat"><span class="n">${r.orders_by_status.cancelled}</span><span class="l">Cancelled</span></div></div>
      <h2>Orders by status</h2><div class="table-wrap"><table><thead><tr>${Object.keys(STATUS).map((s) => html`<th class="num">${STATUS[s][0]}</th>`)}</tr></thead><tbody><tr>${Object.keys(STATUS).map((s) => html`<td class="num">${r.orders_by_status[s]}</td>`)}</tr></tbody></table></div>
      <div class="grid grid-2"><div><h2>By order type</h2>${r.by_type.length ? html`<div class="table-wrap"><table><thead><tr><th>Type</th><th class="num">Orders</th><th class="num">Value</th></tr></thead><tbody>${r.by_type.map((t) => html`<tr><td>${t.order_type === 'print' ? 'Printing' : 'Stationery'}</td><td class="num">${t.n}</td><td class="num">${money(t.value)}</td></tr>`)}</tbody></table></div>` : html`<p class="muted">No orders in this period.</p>`}</div>
      <div><h2>Top services</h2>${r.top_services.length ? html`<div class="table-wrap"><table><thead><tr><th>Service</th><th class="num">Copies</th><th class="num">Revenue</th></tr></thead><tbody>${r.top_services.map((t) => html`<tr><td>${t.name}</td><td class="num">${t.qty}</td><td class="num">${money(t.revenue)}</td></tr>`)}</tbody></table></div>` : html`<p class="muted">No printing orders in this period.</p>`}</div></div>
      <div class="grid grid-2"><div><h2>Top stationery</h2>${r.top_products.length ? html`<div class="table-wrap"><table><thead><tr><th>Product</th><th class="num">Qty</th><th class="num">Revenue</th></tr></thead><tbody>${r.top_products.map((t) => html`<tr><td>${t.name}</td><td class="num">${t.qty}</td><td class="num">${money(t.revenue)}</td></tr>`)}</tbody></table></div>` : html`<p class="muted">No stationery sold in this period.</p>`}</div>
      <div><h2>Low stock now</h2>${r.low_stock.length ? html`<div class="table-wrap"><table><thead><tr><th>Product</th><th class="num">In stock</th></tr></thead><tbody>${r.low_stock.map((p) => html`<tr><td>${p.product_name}</td><td class="num">${p.stock_qty}</td></tr>`)}</tbody></table></div>` : html`<p class="muted">Nothing is below its alert level.</p>`}</div></div>
      <h2>Daily activity</h2>${r.daily.length ? html`<div class="table-wrap"><table><thead><tr><th>Date</th><th class="num">Orders</th><th class="num">Value</th></tr></thead><tbody>${r.daily.map((d) => html`<tr><td>${fmtDate(d.day + ' 00:00:00')}</td><td class="num">${d.orders}</td><td class="num">${money(d.value)}</td></tr>`)}</tbody></table></div>` : html`<p class="muted">No activity in this period.</p>`}`.s;
    } catch (e) { out.innerHTML = ''; showErrors(rf, e); }
  }
  rf.addEventListener('submit', (e) => { e.preventDefault(); load(); });
  $('#print', sec).addEventListener('click', () => window.print());
  await load();
}
