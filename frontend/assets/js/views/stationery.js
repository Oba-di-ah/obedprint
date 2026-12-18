import { api } from '../api.js';
import { addToCart } from '../store.js';
import { html, toast, $, $$, debounce, esc } from '../lib.js';
import { productCard } from './shared.js';

export const title = 'Stationery';

export async function render(root) {
  const cats = await api.get('/product-categories');
  root.innerHTML = html`<div class="container section">
    <div class="section-head"><p class="eyebrow">Stationery</p><h1>Stationery catalogue</h1><p>Add items to your cart and collect them at the shop. Stock levels are shown as available at the time you look.</p></div>
    <form class="filters" role="search" id="filters" novalidate>
      <div class="field"><label for="q">Search</label><input id="q" type="search" placeholder="Search products" autocomplete="off"></div>
      <div class="field"><label for="cat">Category</label><select id="cat"><option value="">All categories</option>${cats.map((c) => html`<option value="${c.category_id}">${c.name}</option>`)}</select></div>
    </form>
    <p class="muted" id="count" aria-live="polite"></p>
    <div class="grid grid-auto" id="grid"></div>
  </div>`.s;
  let products = [];
  const grid = $('#grid', root);
  async function load() {
    const q = $('#q', root).value.trim(); const category_id = $('#cat', root).value;
    grid.setAttribute('aria-busy', 'true');
    try { products = await api.get('/products', { q, category_id }); } catch (e) { grid.innerHTML = `<div class="alert error">${esc(e.message)}</div>`; return; }
    grid.removeAttribute('aria-busy');
    $('#count', root).textContent = products.length ? `${products.length} product${products.length === 1 ? '' : 's'}` : '';
    grid.innerHTML = products.length ? products.map((p) => productCard(p).s).join('') : '<div class="empty">No products match your search.</div>';
  }
  $('#filters', root).addEventListener('submit', (e) => e.preventDefault());
  $('#q', root).addEventListener('input', debounce(load, 300));
  $('#cat', root).addEventListener('change', load);
  grid.addEventListener('click', (e) => {
    const b = e.target.closest('[data-add]'); if (!b) return;
    const p = products.find((x) => String(x.product_id) === b.dataset.add);
    if (p) { addToCart(p); toast(`${p.product_name} added to your cart.`, 'ok'); }
  });
  await load();
}
