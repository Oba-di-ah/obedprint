import { api } from '../api.js';
import { state, addToCart } from '../store.js';
import { html, money, esc, toast, $$ } from '../lib.js';
import { productCard, serviceCard } from './shared.js';

export const title = 'Online printing and stationery';

export async function render(root) {
  const s = state.config.settings;
  const [svc, products] = await Promise.all([api.get('/services').catch(() => ({ services: [] })), api.get('/products').catch(() => [])]);
  const featured = products.slice(0, 4);
  root.innerHTML = html`
  <section class="hero"><div class="container hero-grid">
    <div>
      <p class="eyebrow"><span class="cmyk" aria-hidden="true"><i></i><i></i><i></i><i></i></span> ${s.shop_name}</p>
      <h1>Print online. Collect at the shop.</h1>
      <p class="lead">${s.shop_tagline || 'Upload your document, choose your print options, see an estimate, and collect your finished order in person.'}</p>
      <div class="hero-actions">
        <a class="btn btn-primary" href="#/print-order">Start a print order</a>
        <a class="btn btn-light" href="#/stationery">Shop stationery</a>
      </div>
    </div>
    <aside class="hero-card" aria-label="How order tracking works">
      <h2>Follow every order</h2>
      <ol class="track-demo">
        <li class="done"><span class="dot">1</span>Order received</li>
        <li class="done"><span class="dot">2</span>Reviewed and confirmed</li>
        <li class="now"><span class="dot">3</span>In progress</li>
        <li><span class="dot">4</span>Ready for collection</li>
      </ol>
    </aside>
  </div></section>

  <section class="section"><div class="container">
    <div class="section-head"><p class="eyebrow">How it works</p><h2>From upload to collection in four steps</h2></div>
    <div class="grid grid-4">
      <div class="card flat"><div class="step-num">1</div><h3>Create an account</h3><p class="muted">Register once to keep your orders and details together.</p></div>
      <div class="card flat"><div class="step-num">2</div><h3>Upload and choose</h3><p class="muted">Pick paper size, colour, sides, copies and finishing. The estimate updates as you go.</p></div>
      <div class="card flat"><div class="step-num">3</div><h3>Submit and track</h3><p class="muted">You get an order reference and can follow its status online.</p></div>
      <div class="card flat"><div class="step-num">4</div><h3>Collect and pay</h3><p class="muted">Visit the shop to collect your order and pay in person.</p></div>
    </div>
  </div></section>

  ${svc.services.length ? html`<section class="section band"><div class="container">
    <div class="row between section-head"><div><p class="eyebrow">Services</p><h2>Printing and photocopying</h2></div><a class="btn btn-outline" href="#/services">All services and prices</a></div>
    <div class="grid grid-3">${svc.services.slice(0, 3).map((x) => serviceCard(x))}</div>
  </div></section>` : ''}

  ${featured.length ? html`<section class="section"><div class="container">
    <div class="row between section-head"><div><p class="eyebrow">Stationery</p><h2>Everyday essentials</h2></div><a class="btn btn-outline" href="#/stationery">Browse the catalogue</a></div>
    <div class="grid grid-auto" id="featured">${featured.map((p) => productCard(p))}</div>
  </div></section>` : ''}

  <section class="section-sm"><div class="container grid grid-3">
    <div class="feature"><div class="ico" aria-hidden="true">&#10003;</div><div><h3>Pay at the shop</h3><p class="muted">No online payment needed. Pay when you collect.</p></div></div>
    <div class="feature"><div class="ico" aria-hidden="true">&#9906;</div><div><h3>Private documents</h3><p class="muted">Your files are stored privately and only visible to you and the shop team.</p></div></div>
    <div class="feature"><div class="ico" aria-hidden="true">&#8801;</div><div><h3>Clear order history</h3><p class="muted">See past orders, status updates and any price changes in one place.</p></div></div>
  </div></section>

  <section class="section"><div class="container"><div class="cta-band">
    <div><h2>Ready to print?</h2><p>Upload your document and get an estimate in a minute.</p></div>
    <a class="btn btn-light" href="#/print-order">Start a print order</a>
  </div></div></section>`.s;
  $$('[data-add]', root).forEach((b) => b.addEventListener('click', () => {
    const p = products.find((x) => String(x.product_id) === b.dataset.add);
    if (p) { addToCart(p); toast(`${p.product_name} added to your cart.`, 'ok'); }
  }));
}
