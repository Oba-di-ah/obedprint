// App shell: hash router, layout (header/footer), session bootstrap, guards and error handling.
import { api, ApiError } from './api.js';
import { state, loadConfig, loadSession, setUser, subscribe, cartCount, clearCart } from './store.js';
import { html, esc, raw, toast, skeleton, $, $$ } from './lib.js';

const routes = [
  ['/', () => import('./views/home.js')],
  ['/services', () => import('./views/services.js')],
  ['/stationery', () => import('./views/stationery.js')],
  ['/cart', () => import('./views/cart.js')],
  ['/contact', () => import('./views/contact.js')],
  ['/login', () => import('./views/auth.js').then((m) => ({ render: m.renderLogin, title: 'Log in' }))],
  ['/register', () => import('./views/auth.js').then((m) => ({ render: m.renderRegister, title: 'Create account' }))],
  ['/print-order', () => import('./views/printOrder.js'), 'customer'],
  ['/account', () => import('./views/account.js').then((m) => ({ render: m.renderDashboard, title: 'My account' })), 'customer'],
  ['/orders', () => import('./views/account.js').then((m) => ({ render: m.renderOrders, title: 'My orders' })), 'customer'],
  ['/orders/:ref', () => import('./views/account.js').then((m) => ({ render: m.renderOrder, title: 'Order details' })), 'customer'],
  ['/track', () => import('./views/account.js').then((m) => ({ render: m.renderTrack, title: 'Track an order' })), 'customer'],
  ['/profile', () => import('./views/account.js').then((m) => ({ render: m.renderProfile, title: 'Profile' })), 'customer'],
  ['/admin/login', () => import('./views/admin.js').then((m) => ({ render: m.renderAdminLogin, title: 'Administrator login' }))],
  ['/admin', () => import('./views/admin.js').then((m) => ({ render: m.renderDashboard, title: 'Admin dashboard' })), 'admin'],
  ['/admin/orders', () => import('./views/admin.js').then((m) => ({ render: m.renderOrders, title: 'Orders' })), 'admin'],
  ['/admin/orders/:ref', () => import('./views/admin.js').then((m) => ({ render: m.renderOrder, title: 'Order' })), 'admin'],
  ['/admin/services', () => import('./views/adminCatalog.js').then((m) => ({ render: m.renderServices, title: 'Services & pricing' })), 'admin'],
  ['/admin/products', () => import('./views/adminCatalog.js').then((m) => ({ render: m.renderProducts, title: 'Stationery & stock' })), 'admin'],
  ['/admin/reports', () => import('./views/admin.js').then((m) => ({ render: m.renderReports, title: 'Reports' })), 'admin'],
  ['/admin/settings', () => import('./views/adminCatalog.js').then((m) => ({ render: m.renderSettings, title: 'Settings' })), 'admin'],
].map(([pattern, load, role]) => ({
  load, role,
  keys: [...pattern.matchAll(/:(\w+)/g)].map((m) => m[1]),
  re: new RegExp('^' + pattern.replace(/:(\w+)/g, '([^/]+)') + '$'),
}));

export function parseHash() {
  const h = location.hash.replace(/^#/, '') || '/';
  const [path, qs] = h.split('?');
  return { path: '/' + path.replace(/^\/+|\/+$/g, ''), query: Object.fromEntries(new URLSearchParams(qs || '')) };
}
export const navigate = (path) => { if (location.hash === '#' + path) route(); else location.hash = path; };
const shopName = () => state.config?.settings.shop_name || 'ObedPrint';

function layout() {
  const u = state.user;
  const cur = parseHash().path;
  const a = (href, label, extra = '') => `<a href="#${href}"${cur === href || (href !== '/' && cur.startsWith(href + '/')) ? ' aria-current="page"' : ''}>${esc(label)}${extra}</a>`;
  const count = cartCount();
  const links = [a('/', 'Home'), a('/services', 'Services'), a('/stationery', 'Stationery'), a('/contact', 'Contact')];
  if (u?.type === 'customer') links.push(a('/print-order', 'Print order'), a('/account', 'My account'));
  else if (u?.type === 'admin') links.push(a('/admin', 'Admin dashboard'));
  else links.push(a('/login', 'Log in'));
  links.push(a('/cart', 'Cart', count ? `<span class="badge-count" aria-label="${count} items">${count}</span>` : ''));
  if (u) links.push(`<button type="button" class="link" id="logout-btn">Log out</button>`);
  else links.push(`<a class="btn btn-primary btn-sm" href="#/register">Create account</a>`);
  $('#site-header').innerHTML = `<div class="container nav"><a class="brand" href="#/"><img src="assets/img/logo-mark.svg" alt="" width="38" height="38"><span>${esc(shopName())}</span></a>
    <button class="menu-btn" id="menu-btn" aria-expanded="false" aria-controls="nav-links">Menu</button>
    <nav class="nav-links" id="nav-links" aria-label="Main">${links.join('')}</nav></div>`;
  $('#menu-btn').addEventListener('click', (e) => { const open = $('#nav-links').classList.toggle('open'); e.currentTarget.setAttribute('aria-expanded', String(open)); });
  $('#nav-links').addEventListener('click', (e) => { if (e.target.closest('a')) { $('#nav-links').classList.remove('open'); $('#menu-btn').setAttribute('aria-expanded', 'false'); } });
  $('#logout-btn')?.addEventListener('click', logout);

  const s = state.config?.settings || {};
  $('#site-footer').innerHTML = `<div class="container"><div class="footer-grid">
    <div><p class="brand brand-foot">${esc(shopName())}</p><p>${esc(s.shop_tagline || '')}</p><p class="small">Orders are paid for at the shop. Online payment is not available.</p></div>
    <div><h4>Explore</h4><ul><li><a href="#/services">Printing services</a></li><li><a href="#/stationery">Stationery</a></li><li><a href="#/track">Track an order</a></li><li><a href="#/contact">Contact</a></li></ul></div>
    <div><h4>Visit us</h4><ul>${s.shop_address ? `<li>${esc(s.shop_address)}</li>` : ''}${s.shop_phone ? `<li>${esc(s.shop_phone)}</li>` : ''}${s.opening_hours ? `<li>${esc(s.opening_hours)}</li>` : ''}${!s.shop_address && !s.shop_phone && !s.opening_hours ? '<li>Shop details will be published soon.</li>' : ''}</ul></div>
    </div><div class="footer-bottom"><span>&copy; ${new Date().getFullYear()} ${esc(shopName())}</span><a href="#/admin/login">Staff login</a></div></div>`;
}

async function logout() {
  try { await api.post('/auth/logout'); } catch { /* session may already be gone */ }
  setUser(null); clearCart();
  toast('You have been logged out.', 'ok');
  navigate('/');
}

let renderToken = 0;
export async function route() {
  const token = ++renderToken;
  const { path, query } = parseHash();
  const main = $('#main');
  const hit = routes.map((r) => ({ r, m: r.re.exec(path) })).find((x) => x.m);
  if (!hit) { main.innerHTML = '<div class="container section"><h1>Page not found</h1><p><a href="#/">Back to the home page</a></p></div>'; return; }
  const params = Object.fromEntries(hit.r.keys.map((k, i) => [k, decodeURIComponent(hit.m[i + 1])]));

  const role = hit.r.role;
  if (role === 'customer' && state.user?.type !== 'customer') return navigate('/login?next=' + encodeURIComponent(path + (location.hash.includes('?') ? '?' + location.hash.split('?')[1] : '')));
  if (role === 'admin' && state.user?.type !== 'admin') return navigate('/admin/login');

  main.innerHTML = '';
  main.appendChild(Object.assign(document.createElement('div'), { className: 'container section', innerHTML: skeleton(4).s }));
  try {
    let mod = await hit.r.load();
    if (token !== renderToken) return;
    const view = mod.render ? mod : mod.default;
    layout();
    // Render into a detached container and attach it only if this route is still the current one, so a slow page
    // can never overwrite a newer page when the user navigates quickly.
    const host = document.createElement('div');
    await (view.render || view)(host, { params, query, navigate, user: state.user });
    if (token !== renderToken) return;
    main.replaceChildren(host);
    document.title = `${view.title || mod.title || 'Welcome'} | ${shopName()}`;
  } catch (err) {
    if (token !== renderToken) return;
    if (err instanceof ApiError && err.status === 401) { setUser(null); return navigate(path.startsWith('/admin') ? '/admin/login' : '/login?next=' + encodeURIComponent(path)); }
    console.error(err);
    main.innerHTML = '';
    main.appendChild(Object.assign(document.createElement('div'), { className: 'container section', innerHTML: html`<div class="alert error" role="alert"><strong>We could not load this page.</strong> ${err instanceof ApiError ? err.message : 'Please try again.'}</div><button class="btn btn-outline" id="retry">Try again</button>`.s }));
    $('#retry')?.addEventListener('click', route);
  }
  if (token === renderToken) { main.focus({ preventScroll: true }); window.scrollTo(0, 0); }
}

async function init() {
  try {
    await Promise.all([loadConfig(), loadSession()]);
  } catch (e) {
    $('#main').innerHTML = `<div class="container section"><div class="alert error" role="alert"><strong>The service is temporarily unavailable.</strong> ${esc(e.message || '')} Please try again shortly.</div></div>`;
    layout();
    return;
  }
  subscribe(layout);
  window.addEventListener('hashchange', route);
  await route();
}
init();
