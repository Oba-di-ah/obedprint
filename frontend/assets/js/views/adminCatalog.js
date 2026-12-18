import { api, ApiError } from '../api.js';
import { loadConfig } from '../store.js';
import { html, money, esc, field, checkbox, openDialog, toast, fmtDateTime, debounce, formData, $, $$ } from '../lib.js';
import { route } from '../main.js';
import { shell } from './admin.js';
import { colourLabel, sidesLabel, chargeLabel } from './shared.js';

const activeBadge = (a) => html`<span class="badge ${Number(a) ? 'ok' : ''}">${Number(a) ? 'Active' : 'Inactive'}</span>`;
const BASIS = { page: 'per page', sheet: 'per sheet' };
const CATS = [['printing', 'Printing'], ['photocopying', 'Photocopying'], ['special', 'Special']];

// ---------------------------------------------------------------- Services & pricing
export async function renderServices(root) {
  const d = await api.get('/admin/services');
  const sec = shell(root, '/admin/services', html`<div class="row between"><h1>Services &amp; pricing</h1><button class="btn btn-primary" id="add-service">Add service</button></div>
    <div class="alert info">Prices shown to customers and used for estimates come from the rules below. Sample values are placeholders until you replace them.</div>
    ${d.services.map((s) => {
      const rules = d.price_rules.filter((r) => r.service_id === s.service_id);
      return html`<div class="card stack"><div class="row between"><div><h2>${s.service_name} ${activeBadge(s.active)}</h2><p class="muted small">${CATS.find((c) => c[0] === s.category)?.[1]} &middot; ${s.description || 'No description'}</p></div>
        <div class="row"><button class="btn btn-outline btn-sm" data-edit-service="${s.service_id}">Edit service</button><button class="btn btn-primary btn-sm" data-add-rule="${s.service_id}">Add price</button></div></div>
        ${rules.length ? html`<div class="table-wrap"><table><thead><tr><th>Paper</th><th>Colour</th><th>Sides</th><th class="num">Price</th><th class="num">Min.</th><th>Status</th><th></th></tr></thead><tbody>
          ${rules.map((r) => html`<tr><td>${r.paper_size}</td><td>${colourLabel(r.colour_mode)}</td><td>${sidesLabel(r.sides)}</td><td class="num">${money(r.unit_price)} <span class="muted small">${BASIS[r.price_basis]}</span></td><td class="num">${Number(r.min_charge) > 0 ? money(r.min_charge) : '-'}</td><td>${activeBadge(r.active)}</td><td><button class="btn btn-ghost btn-sm" data-edit-rule="${r.price_id}">Edit</button></td></tr>`)}</tbody></table></div>` : html`<p class="muted">No prices yet. Customers cannot order this service until a price is added.</p>`}</div>`;
    })}
    <div class="grid grid-2"><div class="card stack"><div class="row between"><h2>Finishing options</h2><button class="btn btn-primary btn-sm" id="add-fin">Add</button></div>
      ${d.finishing.length ? html`<div class="table-wrap"><table><thead><tr><th>Name</th><th class="num">Charge</th><th>Status</th><th></th></tr></thead><tbody>${d.finishing.map((f) => html`<tr><td>${f.name}</td><td class="num">${money(f.charge)} <span class="muted small">${chargeLabel(f.charge_type)}</span></td><td>${activeBadge(f.active)}</td><td><button class="btn btn-ghost btn-sm" data-edit-fin="${f.finishing_id}">Edit</button></td></tr>`)}</tbody></table></div>` : html`<p class="muted">None yet.</p>`}</div>
    <div class="card stack"><div class="row between"><h2>Paper sizes</h2><button class="btn btn-primary btn-sm" id="add-paper">Add</button></div>
      <div class="table-wrap"><table><thead><tr><th>Code</th><th>Label</th><th>Status</th><th></th></tr></thead><tbody>${d.paper_sizes.map((p) => html`<tr><td>${p.code}</td><td>${p.label}</td><td>${activeBadge(p.active)}</td><td><button class="btn btn-ghost btn-sm" data-edit-paper="${p.paper_size_id}">Edit</button></td></tr>`)}</tbody></table></div></div></div>`);
  const refresh = () => renderServices(root);
  const by = (arr, key, id) => arr.find((x) => String(x[key]) === String(id));
  const save = (method, path, done) => async (form, close) => { const v = formData(form); await (method === 'put' ? api.put(path, v) : api.post(path, v)); close(); toast(done, 'ok'); refresh(); };

  const serviceForm = (s) => html`${field({ name: 'service_name', label: 'Service name', value: s?.service_name, required: true })}${field({ name: 'category', label: 'Category', value: s?.category || 'printing', options: CATS })}
    ${field({ name: 'description', label: 'Description', value: s?.description || '', textarea: true })}${field({ name: 'sort_order', label: 'Display order', type: 'number', value: s?.sort_order ?? 0 })}${checkbox('active', 'Visible to customers', s ? !!Number(s.active) : true)}`;
  $('#add-service', sec).addEventListener('click', () => openDialog({ title: 'Add service', body: serviceForm(), onSubmit: save('post', '/admin/services', 'Service added.') }));
  $$('[data-edit-service]', sec).forEach((b) => b.addEventListener('click', () => { const s = by(d.services, 'service_id', b.dataset.editService); openDialog({ title: 'Edit service', body: serviceForm(s), onSubmit: save('put', `/admin/services/${s.service_id}`, 'Service saved.') }); }));

  const ruleForm = (r, serviceId) => html`<input type="hidden" name="service_id" value="${r?.service_id ?? serviceId}">
    ${field({ name: 'paper_size_id', label: 'Paper size', value: r?.paper_size_id, options: d.paper_sizes.map((p) => [p.paper_size_id, p.code]) })}
    <div class="two-col">${field({ name: 'colour_mode', label: 'Colour', value: r?.colour_mode || 'bw', options: [['bw', 'Black & white'], ['colour', 'Colour']] })}${field({ name: 'sides', label: 'Sides', value: r?.sides || 'single', options: [['single', 'Single-sided'], ['double', 'Double-sided']] })}</div>
    <div class="two-col">${field({ name: 'unit_price', label: 'Price', value: r?.unit_price, required: true, attrs: 'inputmode="decimal"' })}${field({ name: 'price_basis', label: 'Charged', value: r?.price_basis || 'page', options: [['page', 'Per page'], ['sheet', 'Per sheet']] })}</div>
    <div class="two-col">${field({ name: 'min_charge', label: 'Minimum charge', value: r?.min_charge ?? '0.00', hint: '0 = no minimum', attrs: 'inputmode="decimal"' })}${field({ name: 'effective_from', label: 'Effective from', type: 'date', value: r?.effective_from || new Date().toISOString().slice(0, 10) })}</div>${checkbox('active', 'Active', r ? !!Number(r.active) : true)}`;
  $$('[data-add-rule]', sec).forEach((b) => b.addEventListener('click', () => openDialog({ title: 'Add price', body: ruleForm(null, b.dataset.addRule), onSubmit: save('post', '/admin/price-rules', 'Price added.') })));
  $$('[data-edit-rule]', sec).forEach((b) => b.addEventListener('click', () => { const r = by(d.price_rules, 'price_id', b.dataset.editRule); openDialog({ title: 'Edit price', body: ruleForm(r), onSubmit: save('put', `/admin/price-rules/${r.price_id}`, 'Price saved.') }); }));

  const finForm = (f) => html`${field({ name: 'name', label: 'Name', value: f?.name, required: true })}${field({ name: 'description', label: 'Description', value: f?.description || '' })}
    <div class="two-col">${field({ name: 'charge', label: 'Charge', value: f?.charge, required: true, attrs: 'inputmode="decimal"' })}${field({ name: 'charge_type', label: 'Charged', value: f?.charge_type || 'per_copy', options: [['per_order', 'Once per order'], ['per_copy', 'Per copy'], ['per_page', 'Per page (x copies)']] })}</div>
    ${field({ name: 'sort_order', label: 'Display order', type: 'number', value: f?.sort_order ?? 0 })}${checkbox('active', 'Available to customers', f ? !!Number(f.active) : true)}`;
  $('#add-fin', sec).addEventListener('click', () => openDialog({ title: 'Add finishing option', body: finForm(), onSubmit: save('post', '/admin/finishing', 'Finishing option added.') }));
  $$('[data-edit-fin]', sec).forEach((b) => b.addEventListener('click', () => { const f = by(d.finishing, 'finishing_id', b.dataset.editFin); openDialog({ title: 'Edit finishing option', body: finForm(f), onSubmit: save('put', `/admin/finishing/${f.finishing_id}`, 'Finishing option saved.') }); }));

  const paperForm = (p) => html`${field({ name: 'code', label: 'Code (e.g. A4)', value: p?.code, required: true })}${field({ name: 'label', label: 'Label', value: p?.label, required: true })}${field({ name: 'sort_order', label: 'Display order', type: 'number', value: p?.sort_order ?? 0 })}${checkbox('active', 'Available', p ? !!Number(p.active) : true)}`;
  $('#add-paper', sec).addEventListener('click', () => openDialog({ title: 'Add paper size', body: paperForm(), onSubmit: save('post', '/admin/paper-sizes', 'Paper size added.') }));
  $$('[data-edit-paper]', sec).forEach((b) => b.addEventListener('click', () => { const p = by(d.paper_sizes, 'paper_size_id', b.dataset.editPaper); openDialog({ title: 'Edit paper size', body: paperForm(p), onSubmit: save('put', `/admin/paper-sizes/${p.paper_size_id}`, 'Paper size saved.') }); }));
}

// ---------------------------------------------------------------- Products & stock
export async function renderProducts(root) {
  const sec = shell(root, '/admin/products', html`<div class="row between"><h1>Stationery &amp; stock</h1><div class="row"><button class="btn btn-outline" id="cats">Categories</button><button class="btn btn-primary" id="add-product">Add product</button></div></div>
    <form class="filters" id="pf" novalidate><div class="field"><label for="pq">Search</label><input id="pq" name="q" type="search" placeholder="Name or SKU" autocomplete="off"></div>
    <div class="field"><label class="checkbox-card"><input type="checkbox" name="low" value="1"><span>Low stock only</span></label></div></form><div id="plist" aria-live="polite"></div>`);
  const list = $('#plist', sec); const pf = $('#pf', sec);
  let cache = { products: [], categories: [] };
  async function load() {
    const v = formData(pf);
    try { cache = await api.get('/admin/products', { q: v.q, low: v.low ? 1 : '' }); } catch (e) { list.innerHTML = `<div class="alert error">${esc(e.message)}</div>`; return; }
    list.innerHTML = cache.products.length ? html`<div class="table-wrap"><table><thead><tr><th>Product</th><th>Category</th><th class="num">Price</th><th class="num">Stock</th><th>Status</th><th></th></tr></thead><tbody>
      ${cache.products.map((p) => html`<tr><td><strong>${p.product_name}</strong><br><span class="muted small">${p.sku || 'No SKU'}</span></td><td>${p.category || '-'}</td><td class="num">${money(p.unit_price)}</td>
      <td class="num"><span class="badge ${p.stock_qty <= 0 ? 'bad' : p.stock_qty <= p.low_stock_threshold ? 'warn' : 'ok'}">${p.stock_qty}</span><br><span class="muted small">alert at ${p.low_stock_threshold}</span></td><td>${activeBadge(p.active)}</td>
      <td><div class="row-actions"><button class="btn btn-outline btn-sm" data-edit="${p.product_id}">Edit</button><button class="btn btn-outline btn-sm" data-stock="${p.product_id}">Stock</button><button class="btn btn-ghost btn-sm" data-hist="${p.product_id}">History</button></div></td></tr>`)}</tbody></table></div>`.s : '<div class="card empty">No products found.</div>';
  }
  const pForm = (p, isNew) => html`${field({ name: 'product_name', label: 'Product name', value: p?.product_name, required: true })}
    <div class="two-col">${field({ name: 'sku', label: 'SKU (optional)', value: p?.sku || '' })}${field({ name: 'category_id', label: 'Category', value: p?.category_id || '', options: [['', 'No category'], ...cache.categories.map((c) => [c.category_id, c.name])] })}</div>
    <div class="two-col">${field({ name: 'unit_price', label: 'Price', value: p?.unit_price, required: true, attrs: 'inputmode="decimal"' })}${field({ name: 'low_stock_threshold', label: 'Low-stock alert level', type: 'number', value: p?.low_stock_threshold ?? 5 })}</div>
    ${isNew ? field({ name: 'stock_qty', label: 'Opening stock', type: 'number', value: 0 }) : ''}
    ${field({ name: 'image_url', label: 'Image URL (optional)', value: p?.image_url || '', hint: 'An https:// address or a path on this site.' })}${field({ name: 'description', label: 'Description', value: p?.description || '', textarea: true })}${checkbox('active', 'Visible to customers', p ? !!Number(p.active) : true)}`;
  const send = (method, path, msg) => async (form, close) => { const v = formData(form); if ('category_id' in v && v.category_id === '') v.category_id = null; await (method === 'put' ? api.put(path, v) : api.post(path, v)); close(); toast(msg, 'ok'); load(); };
  $('#add-product', sec).addEventListener('click', () => openDialog({ title: 'Add product', body: pForm(null, true), onSubmit: send('post', '/admin/products', 'Product added.') }));
  list.addEventListener('click', (e) => {
    const b = e.target.closest('button'); if (!b) return;
    const find = (id) => cache.products.find((p) => String(p.product_id) === String(id));
    if (b.dataset.edit) { const p = find(b.dataset.edit); openDialog({ title: 'Edit product', body: pForm(p, false), onSubmit: send('put', `/admin/products/${p.product_id}`, 'Product saved.') }); }
    if (b.dataset.stock) {
      const p = find(b.dataset.stock);
      openDialog({ title: `Stock: ${p.product_name}`, submitLabel: 'Apply', body: html`<p>Current stock: <strong>${p.stock_qty}</strong></p>${field({ name: 'movement_type', label: 'Type', options: [['restock', 'Restock (add)'], ['adjustment', 'Adjustment (add or remove)']] })}
        ${field({ name: 'quantity', label: 'Quantity', type: 'number', required: true, hint: 'Use a negative number to remove stock in an adjustment.' })}${field({ name: 'reason', label: 'Reason', hint: 'Required for adjustments.' })}`,
        onSubmit: async (form, close) => { const v = formData(form); await api.post(`/admin/products/${p.product_id}/stock`, v); close(); toast('Stock updated.', 'ok'); load(); } });
    }
    if (b.dataset.hist) {
      const p = find(b.dataset.hist);
      api.get(`/admin/products/${p.product_id}/stock`).then((h) => openDialog({ title: `Stock history: ${p.product_name}`, submitLabel: 'Done', body: h.length ? html`<ul class="plain">${h.map((m) => html`<li><strong>${m.quantity > 0 ? '+' : ''}${m.quantity}</strong> ${m.movement_type.replace('_', ' ')} <span class="muted small">${fmtDateTime(m.created_at)}${m.admin_name ? ` by ${m.admin_name}` : ''}${m.order_ref ? ` (${m.order_ref})` : ''}</span>${m.reason ? html`<br><span class="small">${m.reason}</span>` : ''}</li>`)}</ul>` : html`<p class="muted">No stock movements yet.</p>`, onSubmit: async (f, close) => close() })).catch((e) => toast(e.message, 'error'));
    }
  });
  $('#cats', sec).addEventListener('click', () => {
    openDialog({ title: 'Product categories', submitLabel: 'Add category', body: html`${cache.categories.length ? html`<ul class="plain">${cache.categories.map((c) => html`<li>${c.name}</li>`)}</ul>` : html`<p class="muted">No categories yet.</p>`}${field({ name: 'name', label: 'New category name', required: true })}`,
      onSubmit: async (form, close) => { await api.post('/admin/categories', { name: form.elements.name.value }); close(); toast('Category added.', 'ok'); await load(); } });
  });
  pf.addEventListener('submit', (e) => e.preventDefault()); pf.addEventListener('change', load); $('#pq', pf).addEventListener('input', debounce(load, 300));
  await load();
}

// ---------------------------------------------------------------- Settings
const TEXTAREAS = new Set(['collection_policy', 'turnaround_info', 'opening_hours']);
const LABELS = { shop_name: 'Shop name', shop_tagline: 'Tagline', shop_address: 'Address', shop_phone: 'Phone', shop_whatsapp: 'WhatsApp number', shop_email: 'Contact email', opening_hours: 'Opening hours', collection_policy: 'Collection and payment policy', turnaround_info: 'Turnaround information', currency_symbol: 'Currency symbol', order_ref_prefix: 'Order reference prefix', max_upload_mb: 'Maximum upload size (MB)', allowed_extensions: 'Accepted file types', stock_policy: 'Deduct stock', payment_methods: 'Payment methods staff can record', file_retention_days: 'Keep customer files for (days)' };

export async function renderSettings(root) {
  const d = await api.get('/admin/settings');
  const sec = shell(root, '/admin/settings', html`<h1>Settings</h1><div class="alert warn">Business details, upload rules and policies must be confirmed with the shop owner before launch. Anything left blank is not shown to customers.</div>
    <form id="sf" class="card" novalidate>
    ${d.settings.map((s) => {
      const label = LABELS[s.key] || s.key;
      if (s.key === 'stock_policy') return field({ name: s.key, label, value: s.value, hint: s.description, options: [['submission', 'When the order is submitted'], ['confirmation', 'When staff confirm the order']] });
      return field({ name: s.key, label, value: s.value, hint: s.key === 'allowed_extensions' ? `${s.description}. Supported: ${d.supported_extensions.join(', ')}` : s.description, textarea: TEXTAREAS.has(s.key) });
    })}<button class="btn btn-primary" type="submit">Save settings</button></form>`);
  const f = $('#sf', sec);
  f.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = $('button[type=submit]', f); btn.disabled = true;
    $$('.field-error', f).forEach((x) => { x.textContent = ''; });
    try { await api.put('/admin/settings', { settings: formData(f) }); await loadConfig(); toast('Settings saved.', 'ok'); route(); }
    catch (err) {
      if (!(err instanceof ApiError)) throw err;
      let first = null;
      for (const [k, m] of Object.entries(err.fields || {})) { const slot = document.getElementById('err-f-' + k); if (slot) { slot.textContent = m; first ??= f.elements[k]; } }
      toast(err.message, 'error'); first?.focus(); btn.disabled = false;
    }
  });
}
