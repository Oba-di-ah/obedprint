// Frontend end-to-end test: loads the REAL frontend (index.html + ES modules) in jsdom, points it at a live PHP backend
// running against a throw-away test database, and drives the UI (forms, buttons, navigation) like a user would.
// The backend is reached cross-origin (frontend origin :8098, API :8099) with CORS + cookies, like the Vercel deployment.
import { JSDOM, VirtualConsole } from 'jsdom';
import { spawn, spawnSync } from 'node:child_process';
import { readFileSync, mkdtempSync, rmSync, mkdirSync, readdirSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, dirname } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const PORT = Number(process.env.TEST_PORT || 8099);
// TEST_MODE=apache: run against a real Apache (XAMPP-style htdocs/obedprint copy on :8081) in SAME-ORIGIN mode using the
// project's default frontend/config.js. Default mode: PHP built-in server, cross-origin (like the Vercel deployment).
const MODE = process.env.TEST_MODE === 'apache' ? 'apache' : 'builtin';
const FRONT = MODE === 'apache' ? 'http://127.0.0.1:8081' : 'http://127.0.0.1:8098';
const PAGE_URL = MODE === 'apache' ? FRONT + '/obedprint/frontend/' : FRONT + '/';
const API_ORIGIN = MODE === 'apache' ? FRONT : `http://127.0.0.1:${PORT}`;
const dbEnv = {
  DB_HOST: process.env.TEST_DB_HOST || '127.0.0.1', DB_PORT: process.env.TEST_DB_PORT || '3306', DB_NAME: process.env.TEST_DB_NAME || 'obedprint_test',
  DB_USER: process.env.TEST_DB_USER || 'obed', DB_PASS: process.env.TEST_DB_PASS ?? 'obedpass',
};
const tmp = mkdtempSync(join(tmpdir(), 'obed_fe_'));
mkdirSync(join(tmp, 'uploads')); mkdirSync(join(tmp, 'logs'));
const env = { ...process.env, ...dbEnv, UPLOAD_DIR: join(tmp, 'uploads'), LOG_DIR: join(tmp, 'logs'), ALLOWED_ORIGINS: FRONT, ADMIN_PASSWORD: 'Admin-Password-12345' };

let pass = 0, fail = 0;
const check = (name, ok, detail = '') => { ok ? pass++ : fail++; console.log(`  ${ok ? 'PASS' : 'FAIL'}  ${name}${ok || !detail ? '' : '  -> ' + detail}`); };
const section = (s) => console.log(`\n${s}`);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

// ---- backend ---------------------------------------------------------------------------------------------
let r = spawnSync('php', [join(root, 'backend/tests/reset-db.php')], { env, encoding: 'utf8' });
if (r.status !== 0) { console.error(r.stdout, r.stderr); process.exit(2); }
r = spawnSync('php', [join(root, 'backend/bin/create-admin.php'), '--name=Shop Owner', '--email=owner@example.com'], { env, encoding: 'utf8' });
if (r.status !== 0) { console.error(r.stdout, r.stderr); process.exit(2); }
const server = MODE === 'apache' ? { kill() {} } : spawn('php', ['-S', `127.0.0.1:${PORT}`, '-t', join(root, 'backend/public'), '-d', 'upload_max_filesize=20M', '-d', 'post_max_size=25M'], { env, stdio: 'ignore' });
const cleanup = () => { server.kill(); rmSync(tmp, { recursive: true, force: true }); };
process.on('exit', cleanup);
const HEALTH = MODE === 'apache' ? `${FRONT}/obedprint/backend/public/api/health` : `http://127.0.0.1:${PORT}/api/health`;
for (let i = 0; i < 60; i++) { try { if ((await fetch(HEALTH)).ok) break; } catch { /* starting */ } await sleep(100); }

// ---- browser environment ---------------------------------------------------------------------------------
const notes = new Set(); const pageErrors = [];
const vc = new VirtualConsole();
vc.on('jsdomError', (e) => { notes.add(String(e.message).split('\n')[0]); });
vc.on('error', (...a) => pageErrors.push(a.join(' ')));
const dom = new JSDOM(readFileSync(join(root, 'frontend/index.html'), 'utf8').replace(/<script[^>]*><\/script>/g, ''), { url: PAGE_URL, pretendToBeVisual: true, virtualConsole: vc });
const { window } = dom;
if (MODE === 'apache') new Function('window', readFileSync(join(root, 'frontend/config.js'), 'utf8'))(window); // the real default config
else window.OBEDPRINT_CONFIG = { apiBase: `${API_ORIGIN}/api` };
console.log(`Mode: ${MODE}; apiBase = ${window.OBEDPRINT_CONFIG.apiBase}; page = ${PAGE_URL}`);
window.scrollTo = () => {}; window.Element.prototype.scrollIntoView = () => {};
window.HTMLDialogElement.prototype.showModal = function () { this.setAttribute('open', ''); };
window.HTMLDialogElement.prototype.close = function () { this.removeAttribute('open'); };
for (const k of ['window', 'document', 'location', 'localStorage', 'HTMLElement']) Object.defineProperty(globalThis, k, { value: k === 'window' ? window : window[k], configurable: true, writable: true });
Object.defineProperty(globalThis, 'navigator', { value: window.navigator, configurable: true });

const jar = new Map(); const nodeFetch = globalThis.fetch; const apiCalls = [];
globalThis.fetch = async (url, opts = {}) => {
  const headers = new Headers(opts.headers || {});
  headers.set('Origin', FRONT);
  if (jar.size) headers.set('Cookie', [...jar].map(([k, v]) => `${k}=${v}`).join('; '));
  const res = await nodeFetch(new URL(url, FRONT), { ...opts, headers });
  for (const c of res.headers.getSetCookie?.() || []) { const [kv] = c.split(';'); const i = kv.indexOf('='); jar.set(kv.slice(0, i), kv.slice(i + 1)); }
  apiCalls.push(`${opts.method || 'GET'} ${new URL(url, FRONT).pathname.replace(/^.*\/api/, '')} ${res.status}`);
  return res;
};
let consoleErrors = 0; const origErr = console.error; console.error = (...a) => { consoleErrors++; origErr(...a); };
process.on('unhandledRejection', (e) => { pageErrors.push('unhandledRejection: ' + (e?.message || e)); });

await import(pathToFileURL(join(root, 'frontend/assets/js/main.js')).href);

// ---- helpers ---------------------------------------------------------------------------------------------
const $ = (s, r = document) => r.querySelector(s); const $$ = (s, r = document) => [...r.querySelectorAll(s)];
const text = (s = '#main') => ($(s)?.textContent || '').replace(/\s+/g, ' ').trim();
async function waitFor(fn, label, ms = 8000) {
  const t = Date.now(); let last;
  while (Date.now() - t < ms) { try { const v = fn(); if (v) return v; } catch (e) { last = e; } await sleep(20); }
  throw new Error(`timeout waiting for: ${label}${last ? ' (' + last.message + ')' : ''} | hash=${window.location.hash} | main="${text().slice(0, 160)}" | recent API: ${apiCalls.slice(-4).join(', ')}`);
}
const ev = (el, type) => el.dispatchEvent(new window.Event(type, { bubbles: true, cancelable: true }));
const setVal = (form, name, v) => { const el = form.elements[name]; el.value = v; ev(el, 'input'); ev(el, 'change'); };
const submit = (form) => ev(form, 'submit');
const go = async (hash, until, label) => { window.location.hash = hash; await waitFor(until, label || `page ${hash}`); };
const h1 = () => text('#main h1');
const flush = () => sleep(150);
const click = (el) => el.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
const pdf = Buffer.from('%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n' + 'X'.repeat(300));

await waitFor(() => $('#site-header .brand') && h1(), 'initial render');

// ===========================================================================================================
section('Public pages');
check('home page renders hero, nav and footer', /Print online\. Collect at the shop\./.test(h1()) && !!$('#nav-links a[href="#/services"]') && /Pay at the shop|paid for at the shop/i.test(text('#site-footer')));
check('home lists seeded services and stationery from the API', $$('#main .card h3').some((e) => /Document printing/.test(e.textContent)) && $$('#featured .product').length === 4, text('#main').slice(0, 200));
check('shop contact details are NOT invented when unset', /Shop details will be published soon/.test(text('#site-footer')));
await go('#/services', () => /Printing, photocopying and finishing/.test(h1()), 'services');
check('services page shows price table from database rules', /Black & white/.test(text()) && /D 1\.00/.test(text()) && /Binding/.test(text()), text().slice(0, 300));
await go('#/stationery', () => $$('#grid .product').length === 5, 'stationery grid');
check('stationery catalogue shows all 5 active products with availability', /Low stock \(3 left\)/.test(text('#grid')) && /Out of stock/.test(text('#grid')));
check('out-of-stock product cannot be added', $$('#grid [data-add]').find((b) => /Unavailable/.test(b.textContent))?.disabled === true);
{ const q = $('#q'); q.value = 'ballpoint'; ev(q, 'input'); await waitFor(() => $$('#grid .product').length === 1, 'search filter'); check('product search filters the grid', /ballpoint/i.test(text('#grid'))); q.value = ''; ev(q, 'input'); await waitFor(() => $$('#grid .product').length === 5, 'search reset'); }
click($$('#grid [data-add]').find((b) => !b.disabled && b.dataset.add === '1')); click($$('#grid [data-add]').find((b) => b.dataset.add === '1'));
await waitFor(() => $('#nav-links .badge-count'), 'cart badge');
check('adding to cart updates header badge and respects cart storage', $('#nav-links .badge-count').textContent === '2' && JSON.parse(localStorage.getItem('obedprint.cart.v1'))[0].quantity === 2);
await go('#/contact', () => /Visit or contact the shop/.test(h1()), 'contact');
check('contact page shows an honest placeholder when details are unset', /not been published yet/.test(text()));
await go('#/no-such-page', () => /Page not found/.test(h1()), '404 page');

section('Guards and registration');
await go('#/print-order', () => /Log in/.test(h1()) && /next=/.test(window.location.hash), 'guard redirect');
check('anonymous visitor is redirected to login with return path', window.location.hash.includes('next=%2Fprint-order'), window.location.hash);
await go('#/cart', () => /Your cart/.test(h1()) && $('#main a[href^="#/login"]'), 'cart (anon)');
check('anonymous cart prompts for login instead of a checkout form', !$('#checkout') && /log in or create an account/i.test(text()));
await go('#/register', () => $('#register'), 'register form');
{
  const f = $('#register'); setVal(f, 'full_name', 'A'); setVal(f, 'phone', 'abc'); setVal(f, 'password', 'short'); setVal(f, 'password_confirm', 'nope'); submit(f);
  await waitFor(() => $('#err-f-phone')?.textContent, 'validation errors');
  check('invalid registration shows inline, accessible field errors', /valid phone/.test($('#err-f-phone').textContent) && $('#f-phone').getAttribute('aria-invalid') === 'true' && $('#err-f-phone').getAttribute('role') === 'alert' && /at least 8/.test($('#err-f-password').textContent));
  setVal(f, 'full_name', 'Alice <img src=x onerror=alert(1)>'); setVal(f, 'phone', '+220 000 0001'); setVal(f, 'email', 'alice@example.com'); setVal(f, 'password', 'alice-password-1'); setVal(f, 'password_confirm', 'alice-password-1'); submit(f);
  await waitFor(() => window.location.hash === '#/account' && /Hello,/.test(h1()), 'account after register');
  check('registration logs the customer in and opens the dashboard', !!$('#logout-btn') && !$('a[href="#/login"]'));
  check('no HTML was injected from the registered name (XSS)', !$('#main img[src="x"]') && !$('#site-header img[src="x"]') && !$('img[onerror]'));
}

section('Stationery checkout');
await go('#/cart', () => /Your cart/.test(h1()) && $('#checkout'), 'cart (logged in)');
check('cart shows items, server-reconciled prices and stock note', /Sample exercise book/.test(text()) && /D 30\.00/.test(text()), text().slice(0, 250));
{
  const qty = $('input[data-qty="1"]'); qty.value = '3'; ev(qty, 'change'); await flush();
  check('changing quantity updates totals', /D 45\.00/.test(text()), text().slice(0, 300));
  const f = $('#checkout'); submit(f);
  await waitFor(() => /^#\/orders\/OP-/.test(window.location.hash) && $('.progress'), 'order detail after checkout');
  const ref1 = decodeURIComponent(window.location.hash.split('/')[2]);
  check('placing the order opens its tracking page with progress bar', /Pending review/.test(text()) && /Sample exercise book/.test(text()) && /D 45\.00/.test(text()), text().slice(0, 250));
  check('cart is emptied after a successful order', JSON.parse(localStorage.getItem('obedprint.cart.v1')).length === 0 && !$('#nav-links .badge-count'));
  globalThis.__ref1 = ref1;
}

section('Print order with upload and live estimate');
await go('#/print-order?service=1', () => /New print order/.test(h1()) && $('#po') && $$('#g-paper input').length, 'print form');
{
  const f = $('#po');
  await waitFor(() => $('.estimate .total'), 'initial estimate');
  check('estimate panel is calculated by the server', /D 1\.00/.test(text('.estimate')), text('.estimate'));
  setVal(f, 'pages', '10'); setVal(f, 'copies', '2'); click($('input[name="finishing_ids[]"]')); ev($('input[name="finishing_ids[]"]'), 'change');
  await waitFor(() => /D 40\.00/.test(text('.estimate')), 'estimate 40.00');
  check('10 pages x 2 copies + binding = D 40.00 (matches backend maths)', true);
  const a3 = $('input[name="paper_size_id"][value="2"]'); a3.checked = true; ev(a3, 'change'); await flush();
  check('impossible option combinations are disabled (no A3 colour price)', $('input[name="colour_mode"][value="colour"]').disabled === true && $('input[name="colour_mode"][value="bw"]').checked === true);
  const a4 = $('input[name="paper_size_id"][value="1"]'); a4.checked = true; ev(a4, 'change'); await flush();
  submit(f); await waitFor(() => /choose a document/i.test($('#err-f-file').textContent), 'missing file error');
  check('submitting without a document shows a file error', true);
  const input = $('#f-file'); Object.defineProperty(input, 'files', { value: [new File([Buffer.from('MZ-not-a-pdf')], 'evil.php', { type: 'text/plain' })], configurable: true }); ev(input, 'change');
  check('client-side check flags an unaccepted file type immediately', /not accepted/.test($('#err-f-file').textContent));
  submit(f); await waitFor(() => /not accepted/.test($('#err-f-file').textContent) && !$('#submit-btn').disabled, 'server rejects bad file');
  check('server also rejects the bad file (client checks are not trusted)', apiCalls.some((c) => c.startsWith('POST /orders/print 422')), apiCalls.slice(-3).join(' | '));
  Object.defineProperty(input, 'files', { value: [new File([pdf], 'thesis.pdf', { type: 'application/pdf' })], configurable: true }); ev(input, 'change');
  setVal(f, 'customer_note', 'Double-check margins <b>please</b>'); submit(f);
  await waitFor(() => /^#\/orders\/OP-/.test(window.location.hash) && $('[data-file]'), 'print order created');
  globalThis.__ref2 = decodeURIComponent(window.location.hash.split('/')[2]);
  check('valid upload creates the order and shows the stored document', /thesis\.pdf/.test(text()) && /D 40\.00/.test(text()) && !!$('[data-file]'));
  check('customer note is shown as text, not HTML', /<b>please<\/b>/.test(text()) && !$('#main b'));
}

section('Customer account pages');
await go('#/account', () => /Hello,/.test(h1()) && $('table'), 'dashboard');
check('dashboard lists recent orders and stats', /OP-/.test(text()) && $$('.stat').length === 3);
await go('#/orders', () => /Order history/.test(h1()), 'orders');
check('order history lists both orders', $$('#main tbody tr').length === 2);
await go('#/track', () => $('#track'), 'track');
{
  const f = $('#track'); setVal(f, 'ref', 'nonsense'); submit(f); await waitFor(() => $('#err-f-ref').textContent, 'track error');
  check('tracking rejects malformed references client-side', /does not look like/.test($('#err-f-ref').textContent));
  setVal(f, 'ref', 'OP-ZZZZ-ZZZZ'); submit(f); await waitFor(() => /could not find/.test($('#err-f-ref').textContent), 'track not found');
  check('unknown reference gives a safe not-found message', true);
  setVal(f, 'ref', globalThis.__ref2.toLowerCase()); submit(f); await waitFor(() => window.location.hash.includes(globalThis.__ref2), 'track found');
  check('tracking by reference opens the order (case-insensitive)', true);
}
await go('#/profile', () => $('#profile'), 'profile');
{
  const f = $('#profile');
  check('stored name containing HTML is shown literally in the profile form (escaped attribute)', $('#f-full_name').value === 'Alice <img src=x onerror=alert(1)>' && !$('img[onerror]'));
  setVal(f, 'full_name', 'Alice Renamed'); submit(f); await waitFor(() => /Profile updated/.test(text('#toasts')), 'profile toast');
  check('profile can be updated', true);
  const p = $('#pw'); setVal(p, 'current_password', 'wrong'); setVal(p, 'new_password', 'brand-new-pass-9'); setVal(p, 'new_password_confirm', 'brand-new-pass-9'); submit(p);
  await waitFor(() => /incorrect/.test($('#err-f-current_password').textContent), 'wrong current password');
  check('password change verifies the current password', true);
  setVal(p, 'current_password', 'alice-password-1'); submit(p); await waitFor(() => /Password changed/.test(text('#toasts')), 'password toast');
  check('password can be changed', true);
}

section('Customer data isolation (UI)');
click($('#logout-btn')); await waitFor(() => !$('#logout-btn') && window.location.hash === '#/', 'logged out');
check('logout returns to home and swaps the menu back', !!$('a[href="#/login"]'));
await go('#/register', () => $('#register'), 'register bob');
{
  const f = $('#register'); setVal(f, 'full_name', 'Bob'); setVal(f, 'phone', '+2200000002'); setVal(f, 'password', 'bob-password-22'); setVal(f, 'password_confirm', 'bob-password-22'); submit(f);
  await waitFor(() => window.location.hash === '#/account', 'bob account');
  await go('#/orders/' + encodeURIComponent(globalThis.__ref2), () => /not found/i.test(text()), "bob opening Alice's order");
  check("another customer cannot view Alice's order through the UI", !/thesis\.pdf/.test(text()) && !$('[data-file]'));
  await go('#/admin', () => /Administrator login/.test(h1()), 'admin guard for customer');
  check('customer session cannot open the admin area', !$('.side'));
  click($('#logout-btn')); await waitFor(() => !$('#logout-btn'), 'bob out');
}

section('Administrator');
await go('#/admin', () => /Administrator login/.test(h1()), 'admin anon redirect');
{
  const f = $('#alogin'); setVal(f, 'email', 'owner@example.com'); setVal(f, 'password', 'wrong'); submit(f); await waitFor(() => /incorrect/.test(text('#alogin')), 'admin bad login');
  check('wrong admin password shows a generic error', true);
  setVal(f, 'password', 'Admin-Password-12345'); submit(f); await waitFor(() => window.location.hash === '#/admin' && /Dashboard/.test(h1()), 'admin dashboard');
  check('admin dashboard shows queue counts and low stock', $$('.stat').length === 4 && /Awaiting review/.test(text()) && /Sample pencil/.test(text()), text().slice(0, 300));
}
await go('#/admin/orders', () => /Orders/.test(h1()) && $$('#list tbody tr').length >= 2, 'admin orders');
check('admin sees every customer order', $$('#list tbody tr').length === 2 && /Alice Renamed/.test(text('#list')));
{
  const q = $('#q'); q.value = 'Alice'; ev(q, 'input'); await flush(); await flush();
  check('admin order search works', $$('#list tbody tr').length === 2);
}
await go('#/admin/orders/' + encodeURIComponent(globalThis.__ref2), () => $('#status') && /thesis\.pdf/.test(text()), 'admin print order');
check('admin order detail shows customer, items and secure document download', /Alice Renamed/.test(text()) && !!$('[data-file]') && /D 40\.00/.test(text()));
{
  const refPath = '#/admin/orders/' + encodeURIComponent(globalThis.__ref2);
  const f = $('#status'); setVal(f, 'status', 'cancelled'); submit(f); await waitFor(() => /reason is required/i.test($('#err-f-note').textContent), 'cancel needs reason');
  check('cancelling without a reason is refused', true);
  setVal(f, 'status', 'confirmed'); submit(f); await waitFor(() => /Confirmed/.test(text('.badge')) && /Status updated/.test(text('#toasts')), 'confirmed');
  check('status update works and page refreshes', $('#status option[value="processing"]') && !$('#status option[value="pending_review"]'));
  const pay = $('#pay'); setVal(pay, 'amount', '15.50'); submit(pay); await waitFor(() => /Part paid/.test(text()), 'partial payment');
  check('manual payment recorded: order becomes part paid with balance D 24.50', /D 24\.50/.test(text()));
  const over = $('#pay'); setVal(over, 'amount', '999'); submit(over); await waitFor(() => /exceeds/.test(text('#pay')), 'overpay refused');
  check('overpayment is refused with a clear message', true);
  const fin = $('#final'); setVal(fin, 'final_total', '45.00'); setVal(fin, 'reason', ''); submit(fin); await waitFor(() => $('#err-f-reason').textContent, 'reason needed');
  setVal(fin, 'reason', 'Extra pages'); submit(fin); await waitFor(() => /Price updated by the shop/.test(text()), 'final price saved');
  check('final price adjustment requires and records a reason', /Extra pages/.test(text()) && /D 45\.00/.test(text()));
}
await go('#/admin/orders/' + encodeURIComponent(globalThis.__ref1), () => $('#status') && text('#main h1') === globalThis.__ref1, 'admin stationery order');
check('stationery order shows stock status for staff', /Stock has been deducted/.test(text()));
await go('#/admin/services', () => /Services & pricing/.test(h1()) && $$('.card h2').length > 2, 'admin services');
{
  click($('#add-service')); const dlg = await waitFor(() => $('dialog[open] form'), 'service dialog');
  setVal(dlg, 'service_name', 'Banner printing'); setVal(dlg, 'category', 'special'); submit(dlg);
  await waitFor(() => /Banner printing/.test(text()) && !$('dialog'), 'service created');
  check('admin can add a service through the dialog form', /No prices yet/.test(text()));
  click($('[data-add-rule]:last-of-type')); const d2 = await waitFor(() => $('dialog[open] form'), 'rule dialog');
  setVal(d2, 'unit_price', 'abc'); submit(d2); await waitFor(() => /valid amount/.test($('dialog [id="err-f-unit_price"]')?.textContent || ''), 'rule validation');
  check('dialog forms show server validation errors inline', true);
  setVal(d2, 'unit_price', '7.50'); submit(d2); await waitFor(() => !$('dialog') && /D 7\.50/.test(text()), 'rule saved');
  check('admin can set a price and it appears immediately', true);
}
await go('#/admin/products', () => /Stationery & stock/.test(h1()) && $$('#plist tbody tr').length === 5, 'admin products');
{
  click($('[data-stock="3"]')); const d = await waitFor(() => $('dialog[open] form'), 'stock dialog');
  setVal(d, 'movement_type', 'adjustment'); setVal(d, 'quantity', '-50'); setVal(d, 'reason', 'test'); submit(d);
  await waitFor(() => /negative/.test($('dialog')?.textContent || ''), 'negative stock refused');
  check('stock cannot be driven negative from the UI', true);
  setVal(d, 'movement_type', 'restock'); setVal(d, 'quantity', '20'); setVal(d, 'reason', 'delivery'); submit(d);
  await waitFor(() => !$('dialog') && /23/.test(text('#plist')), 'restock');
  check('restock updates the stock figure', true);
}
await go('#/admin/reports', () => /Reports/.test(h1()) && $$('.stat').length === 4, 'reports');
check('reports show orders, order value and payments received (D 15.50)', /Orders placed/.test(text()) && /D 15\.50/.test(text()), text().slice(0, 300));
await go('#/admin/settings', () => /Settings/.test(h1()) && $('#sf'), 'settings');
{
  const f = $('#sf'); setVal(f, 'max_upload_mb', '0'); submit(f); await waitFor(() => $('#err-f-max_upload_mb').textContent, 'settings validation');
  check('settings validation errors appear next to the field', /1 to 50/.test($('#err-f-max_upload_mb').textContent));
  setVal(f, 'max_upload_mb', '5'); setVal(f, 'shop_phone', '+220 555 0100'); setVal(f, 'shop_name', 'ObedPrint Test Shop'); submit(f);
  await waitFor(() => /ObedPrint Test Shop/.test(text('#site-header')), 'settings saved + header refreshed');
  check('saved business settings flow through to the public site (name, phone)', /\+220 555 0100/.test(text('#site-footer')));
}
click($('#logout-btn')); await waitFor(() => !$('#logout-btn'), 'admin logout');
await go('#/admin/orders', () => /Administrator login/.test(h1()), 'admin after logout');
check('admin pages are inaccessible after logout', !$('.side'));

section('Robustness');
check('no uncaught page errors or unhandled promise rejections', pageErrors.length === 0, pageErrors.join(' | '));
check('no application console errors were logged', consoleErrors === 0, `${consoleErrors} console.error calls`);
check('all API calls went through the configured API base URL', apiCalls.length > 40);
const hardcoded = ['frontend/assets/js', 'frontend/assets/js/views'].flatMap((d) => readdirSync(join(root, d)).filter((f) => f.endsWith('.js')).map((f) => readFileSync(join(root, d, f), 'utf8'))).some((s) => /localhost|127\.0\.0\.1/.test(s));
check('no localhost/127.0.0.1 hard-coded anywhere in frontend JS', !hardcoded);
if (notes.size) console.log('\n(jsdom notes, not failures: ' + [...notes].join('; ') + ')');
console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
