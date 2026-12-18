// Reusable view fragments.
import { html, money, esc } from '../lib.js';

const BASIS = { page: 'per page', sheet: 'per sheet' };
export const colourLabel = (c) => (c === 'bw' ? 'Black & white' : 'Colour');
export const sidesLabel = (s) => (s === 'single' ? 'Single-sided' : 'Double-sided');
export const chargeLabel = (t) => ({ per_order: 'per order', per_copy: 'per copy', per_page: 'per page' }[t] || t);

export function fromPrice(rules) {
  if (!rules?.length) return null;
  return Math.min(...rules.map((r) => Number(r.unit_price)));
}

export function serviceCard(svc) {
  const from = fromPrice(svc.rules);
  return html`<article class="card"><span class="badge brand">${svc.category === 'photocopying' ? 'Photocopying' : svc.category === 'special' ? 'Special' : 'Printing'}</span>
    <h3>${svc.service_name}</h3><p class="muted">${svc.description || ''}</p>
    <p>${from === null ? html`<span class="muted">Contact the shop for pricing</span>` : html`From <span class="price">${money(from)}</span> <span class="muted small">${BASIS[svc.rules[0].price_basis] || ''}</span>`}</p>
    <a class="btn btn-outline btn-sm" href="#/print-order?service=${svc.service_id}">Order this</a></article>`;
}

export function productCard(p) {
  const out = p.availability === 'out_of_stock';
  const avail = { in_stock: ['In stock', 'ok'], low_stock: [`Low stock (${p.stock_qty} left)`, 'warn'], out_of_stock: ['Out of stock', 'bad'] }[p.availability];
  const img = p.image_url ? html`<img src="${p.image_url}" alt="" loading="lazy">` : html`<span aria-hidden="true">${(p.product_name || '?').trim().charAt(0).toUpperCase()}</span>`;
  return html`<article class="card product"><div class="product-img">${img}</div><div class="product-body">
    <span class="muted small">${p.category || 'Stationery'}</span><h3>${p.product_name}</h3>
    <p class="muted small">${p.description || ''}</p>
    <div class="product-foot"><span class="price">${money(p.unit_price)}</span><span class="badge ${avail[1]}">${avail[0]}</span></div>
    <button class="btn btn-primary btn-sm btn-block" data-add="${p.product_id}"${out ? ' disabled' : ''}>${out ? 'Unavailable' : 'Add to cart'}</button>
  </div></article>`;
}

export function orderTotals(o) {
  const total = o.final_total ?? o.estimated_total;
  return html`<dl class="kv">
    <dt>Estimated total</dt><dd>${money(o.estimated_total)}</dd>
    ${o.final_total !== null && o.final_total !== undefined ? html`<dt>Final total</dt><dd>${money(o.final_total)}</dd>` : ''}
    <dt>Paid so far</dt><dd>${money(o.amount_paid)}</dd><dt>Balance to pay at the shop</dt><dd>${money(o.balance)}</dd></dl>`;
}

import { STATUS, statusBadge, paymentBadge, fmtDateTime, fmtBytes } from '../lib.js';
const FLOW = ['pending_review', 'confirmed', 'processing', 'ready_for_collection', 'collected'];

export function progressBar(status) {
  if (status === 'cancelled') return html`<p class="alert error" role="status"><strong>This order was cancelled.</strong></p>`;
  const idx = FLOW.indexOf(status);
  return html`<ol class="progress" aria-label="Order progress">${FLOW.map((s, i) => html`<li class="${i < idx ? 'done' : i === idx ? 'current' : ''}"${i === idx ? ' aria-current="step"' : ''}>${STATUS[s][0]}</li>`)}</ol>`;
}

export function itemsTable(o) {
  return html`<div class="table-wrap"><table><caption class="small muted">Order items</caption><thead><tr><th>Item</th><th class="num">Qty</th><th class="num">Unit</th><th class="num">Total</th></tr></thead><tbody>
    ${o.items.map((i) => html`<tr><td>${i.description}</td><td class="num">${i.quantity}</td><td class="num">${money(i.unit_price)}</td><td class="num">${money(i.line_total)}</td></tr>`)}
  </tbody></table></div>`;
}

export function historyList(o, admin = false) {
  return html`<ol class="timeline">${[...o.history].reverse().map((h) => html`<li><strong>${STATUS[h.new_status]?.[0] || h.new_status}</strong> <span class="muted small">${fmtDateTime(h.changed_at)}${admin && h.changed_by ? ` by ${h.changed_by}` : ''}</span>${h.note ? html`<br><span class="small">${h.note}</span>` : ''}</li>`)}</ol>`;
}

export function priceChanges(o) {
  if (!o.price_changes.length) return '';
  return html`<div class="alert info"><strong>Price updated by the shop</strong>${o.price_changes.map((c) => html`<br>${c.old_total ? money(c.old_total) : ''} &rarr; ${money(c.new_total)} <span class="small">(${fmtDateTime(c.changed_at)})</span>: ${c.reason}`)}</div>`;
}
export { statusBadge, paymentBadge, fmtDateTime, fmtBytes };
