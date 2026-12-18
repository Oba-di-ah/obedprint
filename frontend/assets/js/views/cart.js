import { api, ApiError } from '../api.js';
import { state, setCartQty, removeFromCart, clearCart, replaceCart } from '../store.js';
import { html, money, esc, field, busy, showErrors, clearErrors, formData, toast, $, $$ } from '../lib.js';
import { navigate } from '../main.js';

export const title = 'Your cart';

export async function render(root) {
  // Reconcile the saved cart with current prices/stock from the server (the server re-checks everything on submit).
  let notes = [];
  if (state.cart.length) {
    try {
      const products = await api.get('/products');
      const byId = new Map(products.map((p) => [p.product_id, p]));
      const next = [];
      for (const l of state.cart) {
        const p = byId.get(l.product_id);
        if (!p || p.stock_qty <= 0) { notes.push(`"${l.name}" is no longer available and was removed.`); continue; }
        const qty = Math.min(l.quantity, p.stock_qty);
        if (qty < l.quantity) notes.push(`Quantity for "${p.product_name}" was reduced to ${qty} (available stock).`);
        next.push({ product_id: p.product_id, name: p.product_name, unit_price: p.unit_price, stock_qty: p.stock_qty, quantity: qty });
      }
      replaceCart(next);
    } catch { /* offline: keep local copy, server validates on submit */ }
  }
  draw(root, notes);
}

function draw(root, notes) {
  const cart = state.cart;
  const total = cart.reduce((n, l) => n + Math.round(Number(l.unit_price) * 100) * l.quantity, 0) / 100;
  const user = state.user;
  root.innerHTML = html`<div class="container section"><div class="section-head"><p class="eyebrow">Stationery</p><h1>Your cart</h1></div>
    ${notes.map((n) => html`<div class="alert warn" role="status">${n}</div>`)}
    ${cart.length === 0 ? html`<div class="card empty"><p>Your cart is empty.</p><a class="btn btn-primary" href="#/stationery">Browse stationery</a></div>` : html`
    <div class="split"><div class="card"><div class="table-wrap"><table><caption class="small muted">Items in your cart</caption><thead><tr><th>Item</th><th class="num">Price</th><th>Qty</th><th class="num">Total</th><th><span class="sr-only">Remove</span></th></tr></thead><tbody>
      ${cart.map((l) => html`<tr><td>${l.name}${l.stock_qty ? html`<br><span class="muted small">${l.stock_qty} available</span>` : ''}</td><td class="num">${money(l.unit_price)}</td>
        <td><label class="sr-only" for="qty-${l.product_id}">Quantity for ${l.name}</label><input id="qty-${l.product_id}" type="number" min="1" max="${l.stock_qty || 1000}" value="${l.quantity}" data-qty="${l.product_id}" class="qty"></td>
        <td class="num">${money(Math.round(Number(l.unit_price) * 100) * l.quantity / 100)}</td>
        <td><button class="btn btn-ghost btn-sm" data-remove="${l.product_id}" aria-label="Remove ${l.name}">Remove</button></td></tr>`)}
    </tbody></table></div></div>
    <aside class="card stack sticky"><h2>Order summary</h2><dl class="kv"><dt>Items</dt><dd>${cart.reduce((n, l) => n + l.quantity, 0)}</dd><dt>Estimated total</dt><dd>${money(total)}</dd></dl>
      <p class="muted small">You pay at the shop when you collect. The shop confirms the final total.</p>
      ${user?.type === 'customer' ? html`<form id="checkout" novalidate>
        ${field({ name: 'contact_phone', label: 'Contact phone', type: 'tel', value: user.phone || '', autocomplete: 'tel' })}
        ${field({ name: 'customer_note', label: 'Note for the shop (optional)', textarea: true, attrs: 'maxlength="1000"' })}
        <button class="btn btn-primary btn-block" type="submit">Place order</button></form>`
      : user?.type === 'admin' ? html`<div class="alert info">Administrators cannot place customer orders.</div>`
      : html`<div class="alert info">Please log in or create an account to place your order. Your cart will be kept.</div>
        <a class="btn btn-primary btn-block" href="#/login?next=${encodeURIComponent('/cart')}">Log in to continue</a><a class="btn btn-outline btn-block" href="#/register?next=${encodeURIComponent('/cart')}">Create an account</a>`}
      <button class="btn btn-ghost btn-sm" id="clear">Empty cart</button></aside></div>`}
  </div>`.s;

  $$('[data-qty]', root).forEach((i) => i.addEventListener('change', () => { setCartQty(Number(i.dataset.qty), parseInt(i.value, 10) || 1); draw(root, []); }));
  $$('[data-remove]', root).forEach((b) => b.addEventListener('click', () => { removeFromCart(Number(b.dataset.remove)); draw(root, []); }));
  $('#clear', root)?.addEventListener('click', () => { clearCart(); draw(root, []); });
  const form = $('#checkout', root);
  form?.addEventListener('submit', async (e) => {
    e.preventDefault(); clearErrors(form);
    const btn = $('button[type=submit]', form); busy(btn, true, 'Placing order');
    try {
      const v = formData(form);
      const res = await api.post('/orders/stationery', { contact_phone: v.contact_phone, customer_note: v.customer_note, items: state.cart.map((l) => ({ product_id: l.product_id, quantity: l.quantity })) });
      clearCart(); toast(`Order ${res.order_ref} placed.`, 'ok'); navigate('/orders/' + encodeURIComponent(res.order_ref));
    } catch (err) { if (err instanceof ApiError) { showErrors(form, err); if (err.status === 422 && /stock|available/i.test(err.message)) { const r = await api.get('/products').catch(() => null); if (r) { /* refresh stock figures */ } } } else throw err; }
    finally { busy(btn, false); }
  });
}
