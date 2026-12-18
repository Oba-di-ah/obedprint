import { api, ApiError, downloadFile } from '../api.js';
import { state, setUser } from '../store.js';
import { html, money, esc, field, busy, showErrors, clearErrors, formData, toast, fmtDate, fmtDateTime, fmtBytes, statusBadge, paymentBadge, STATUS, $, $$ } from '../lib.js';
import { navigate } from '../main.js';
import { progressBar, itemsTable, historyList, priceChanges, orderTotals } from './shared.js';

const ordersTable = (rows) => html`<div class="table-wrap"><table><caption class="sr-only">Your orders</caption><thead><tr><th>Reference</th><th>Type</th><th>Date</th><th>Status</th><th>Payment</th><th class="num">Total</th></tr></thead><tbody>
  ${rows.map((o) => html`<tr><td><a href="#/orders/${encodeURIComponent(o.order_ref)}"><strong>${o.order_ref}</strong></a></td><td>${o.order_type === 'print' ? 'Printing' : 'Stationery'}</td><td>${fmtDate(o.order_date)}</td><td>${statusBadge(o.status)}</td><td>${paymentBadge(o.payment_status)}</td><td class="num">${money(o.final_total ?? o.estimated_total)}</td></tr>`)}
</tbody></table></div>`;

export async function renderDashboard(root) {
  const orders = await api.get('/orders');
  const active = orders.filter((o) => !['collected', 'cancelled'].includes(o.status));
  const ready = orders.filter((o) => o.status === 'ready_for_collection');
  root.innerHTML = html`<div class="container section"><div class="row between section-head"><div><p class="eyebrow">My account</p><h1>Hello, ${state.user.full_name.split(' ')[0]}</h1></div>
      <div class="row"><a class="btn btn-primary" href="#/print-order">New print order</a><a class="btn btn-outline" href="#/stationery">Shop stationery</a></div></div>
    ${ready.length ? html`<div class="alert ok" role="status"><strong>${ready.length === 1 ? 'An order is' : `${ready.length} orders are`} ready for collection:</strong> ${ready.map((o, i) => html`${i ? ', ' : ' '}<a href="#/orders/${encodeURIComponent(o.order_ref)}">${o.order_ref}</a>`)}</div>` : ''}
    <div class="grid grid-3"><div class="stat"><span class="n">${orders.length}</span><span class="l">Total orders</span></div><div class="stat"><span class="n">${active.length}</span><span class="l">In progress</span></div><div class="stat"><span class="n">${orders.filter((o) => o.payment_status !== 'paid' && o.status !== 'cancelled').length}</span><span class="l">To pay at the shop</span></div></div>
    <h2>Recent orders</h2>
    ${orders.length ? ordersTable(orders.slice(0, 5)) : html`<div class="card empty"><p>You have not placed any orders yet.</p><a class="btn btn-primary" href="#/print-order">Start your first order</a></div>`}
    ${orders.length > 5 ? html`<p><a href="#/orders">View all orders</a></p>` : ''}
    <div class="row"><a href="#/track">Track an order by reference</a><a href="#/profile">Edit profile and password</a></div></div>`.s;
}

export async function renderOrders(root) {
  const orders = await api.get('/orders');
  root.innerHTML = html`<div class="container section"><div class="section-head"><p class="eyebrow">My account</p><h1>Order history</h1></div>
    ${orders.length ? ordersTable(orders) : html`<div class="card empty"><p>No orders yet.</p></div>`}</div>`.s;
}

export async function renderTrack(root) {
  root.innerHTML = html`<div class="container section"><div class="card form-card"><h1>Track an order</h1><p class="muted">Enter the reference you received when you placed the order, for example <code>OP-AB12-CD34</code>.</p>
    <form id="track" novalidate>${field({ name: 'ref', label: 'Order reference', required: true, attrs: 'autocapitalize="characters" spellcheck="false"' })}<button class="btn btn-primary btn-block" type="submit">Find order</button></form></div></div>`.s;
  const form = $('#track', root);
  form.addEventListener('submit', async (e) => {
    e.preventDefault(); clearErrors(form);
    const ref = form.elements.ref.value.trim().toUpperCase();
    if (!/^[A-Z0-9]{1,6}-[A-Z0-9]{4}-[A-Z0-9]{4}$/.test(ref)) { showErrors(form, { fields: { ref: 'That does not look like an order reference.' } }); return; }
    try { await api.get('/orders/' + encodeURIComponent(ref)); navigate('/orders/' + encodeURIComponent(ref)); }
    catch (err) { showErrors(form, { fields: { ref: err.status === 404 ? 'We could not find an order with that reference on your account.' : err.message } }); }
  });
}

export async function renderOrder(root, { params }) {
  let o;
  try { o = await api.get('/orders/' + encodeURIComponent(params.ref)); }
  catch (e) { if (e.status === 404) { root.innerHTML = html`<div class="container section"><div class="alert error">Order not found on your account.</div><a class="btn btn-outline" href="#/orders">Back to my orders</a></div>`.s; return; } throw e; }
  root.innerHTML = html`<div class="container section"><p><a href="#/orders">&larr; All orders</a></p>
    <div class="row between section-head"><div><p class="eyebrow">${o.order_type === 'print' ? 'Printing order' : 'Stationery order'}</p><h1>${o.order_ref}</h1><p class="muted">Placed ${fmtDateTime(o.order_date)}</p></div><div class="row">${statusBadge(o.status)} ${paymentBadge(o.payment_status)}</div></div>
    ${progressBar(o.status)}
    ${o.status === 'ready_for_collection' ? html`<div class="alert ok"><strong>Your order is ready.</strong> Please collect it at the shop and pay the balance shown below.</div>` : ''}
    ${o.status === 'cancelled' && o.cancel_reason ? html`<div class="alert error">Reason: ${o.cancel_reason}</div>` : ''}
    ${priceChanges(o)}
    <div class="split"><div class="stack">
      <div class="card stack"><h2>Items</h2>${itemsTable(o)}${o.customer_note ? html`<p><strong>Your note:</strong> ${o.customer_note}</p>` : ''}</div>
      ${o.files.length ? html`<div class="card stack"><h2>Your documents</h2>${o.files.map((f) => html`<div class="row between"><span>${f.original_name} <span class="muted small">(${fmtBytes(f.file_size)})</span></span><button class="btn btn-outline btn-sm" data-file="${f.upload_id}" data-name="${f.original_name}">Download</button></div>`)}</div>` : ''}
      <div class="card"><h2>Progress</h2>${historyList(o)}</div></div>
      <aside class="card stack sticky"><h2>Payment</h2>${orderTotals(o)}<p class="muted small">Payment is made at the shop. Recorded payments appear here after staff update your order.</p></aside></div></div>`.s;
  $$('[data-file]', root).forEach((b) => b.addEventListener('click', async () => {
    busy(b, true, 'Downloading');
    try { await downloadFile(`/orders/${encodeURIComponent(o.order_ref)}/files/${b.dataset.file}`, b.dataset.name); } catch (e) { toast(e.message, 'error'); } finally { busy(b, false); }
  }));
}

export async function renderProfile(root) {
  const u = state.user;
  root.innerHTML = html`<div class="container section"><div class="section-head"><p class="eyebrow">My account</p><h1>Profile and password</h1></div>
    <div class="grid grid-2"><form class="card" id="profile" novalidate><h2>Your details</h2>
      ${field({ name: 'full_name', label: 'Full name', value: u.full_name, required: true, autocomplete: 'name' })}
      ${field({ name: 'phone', label: 'Phone number', type: 'tel', value: u.phone || '', required: true, autocomplete: 'tel' })}
      ${field({ name: 'email', label: 'Email (optional)', type: 'email', value: u.email || '', autocomplete: 'email' })}
      <button class="btn btn-primary" type="submit">Save changes</button></form>
    <form class="card" id="pw" novalidate><h2>Change password</h2>
      ${field({ name: 'current_password', label: 'Current password', type: 'password', required: true, autocomplete: 'current-password' })}
      ${field({ name: 'new_password', label: 'New password', type: 'password', required: true, autocomplete: 'new-password', hint: 'At least 8 characters.' })}
      ${field({ name: 'new_password_confirm', label: 'Confirm new password', type: 'password', required: true, autocomplete: 'new-password' })}
      <button class="btn btn-primary" type="submit">Change password</button></form></div></div>`.s;
  const submit = (id, fn) => { const f = $(id, root); f.addEventListener('submit', async (e) => { e.preventDefault(); clearErrors(f); const b = $('button[type=submit]', f); busy(b, true, 'Saving'); try { await fn(f); } catch (err) { if (err instanceof ApiError) showErrors(f, err); else throw err; } finally { busy(b, false); } }); };
  submit('#profile', async (f) => { const r = await api.put('/account/profile', formData(f)); setUser(r.user); toast('Profile updated.', 'ok'); });
  submit('#pw', async (f) => { await api.post('/account/password', formData(f)); f.reset(); toast('Password changed.', 'ok'); });
}
