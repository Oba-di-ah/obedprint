import { state } from '../store.js';
import { html } from '../lib.js';

export const title = 'Contact';

export async function render(root) {
  const s = state.config.settings;
  const digits = (s.shop_whatsapp || '').replace(/[^\d]/g, '');
  const rows = [['Address', s.shop_address], ['Phone', s.shop_phone], ['WhatsApp', s.shop_whatsapp], ['Email', s.shop_email], ['Opening hours', s.opening_hours]].filter(([, v]) => v);
  root.innerHTML = html`<div class="container section"><div class="section-head"><p class="eyebrow">Contact</p><h1>Visit or contact the shop</h1></div>
    <div class="grid grid-2">
      <div class="card">${rows.length ? html`<dl class="kv">${rows.map(([k, v]) => html`<dt>${k}</dt><dd>${v}</dd>`)}</dl>
        <div class="row">${s.shop_phone ? html`<a class="btn btn-outline btn-sm" href="tel:${s.shop_phone.replace(/[^\d+]/g, '')}">Call</a>` : ''}${digits.length >= 7 ? html`<a class="btn btn-outline btn-sm" href="https://wa.me/${digits}" rel="noopener">WhatsApp</a>` : ''}${s.shop_email ? html`<a class="btn btn-outline btn-sm" href="mailto:${s.shop_email}">Email</a>` : ''}</div>`
        : html`<div class="alert info">The shop's contact details have not been published yet. Please check back soon.</div>`}</div>
      <div class="card stack"><h3>Collection and payment</h3>
        <p>${s.collection_policy || 'Orders are collected at the shop and paid for in person. Online payment is not available.'}</p>
        ${s.turnaround_info ? html`<h3>Turnaround</h3><p>${s.turnaround_info}</p>` : ''}</div>
    </div></div>`.s;
}
