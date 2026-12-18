import { api } from '../api.js';
import { html, money } from '../lib.js';
import { colourLabel, sidesLabel, chargeLabel } from './shared.js';

export const title = 'Services and prices';
const BASIS = { page: 'per page', sheet: 'per sheet' };

export async function render(root) {
  const data = await api.get('/services');
  root.innerHTML = html`<div class="container section">
    <div class="section-head"><p class="eyebrow">Services</p><h1>Printing, photocopying and finishing</h1>
      <p>Prices below are set by the shop and applied automatically when you create an order. The final price is confirmed by the shop after your document is reviewed.</p></div>
    ${data.services.length === 0 ? html`<div class="alert info">Services will be listed here soon.</div>` : data.services.map((s) => html`
      <article class="card stack" id="service-${s.service_id}">
        <div class="row between"><div><h2>${s.service_name}</h2><p class="muted">${s.description || ''}</p></div>
          <a class="btn btn-primary" href="#/print-order?service=${s.service_id}">Order this service</a></div>
        ${s.rules.length ? html`<div class="table-wrap"><table><caption class="small muted">Price list</caption><thead><tr><th>Paper</th><th>Colour</th><th>Sides</th><th class="num">Price</th></tr></thead><tbody>
          ${s.rules.map((r) => html`<tr><td>${r.paper_size}</td><td>${colourLabel(r.colour_mode)}</td><td>${sidesLabel(r.sides)}</td><td class="num">${money(r.unit_price)} <span class="muted small">${BASIS[r.price_basis]}</span>${Number(r.min_charge) > 0 ? html`<br><span class="muted small">Minimum ${money(r.min_charge)}</span>` : ''}</td></tr>`)}
          </tbody></table></div>` : html`<p class="alert info">Prices for this service have not been published yet. Please contact the shop.</p>`}
      </article><br>`)}
    ${data.finishing.length ? html`<article class="card stack"><h2>Finishing options</h2><p class="muted">Add finishing when you place a printing order.</p>
      <div class="grid grid-3">${data.finishing.map((f) => html`<div class="card flat"><h3>${f.name}</h3><p class="muted small">${f.description || ''}</p><p class="price">${money(f.charge)} <span class="muted small">${chargeLabel(f.charge_type)}</span></p></div>`)}</div></article>` : ''}
  </div>`.s;
}
