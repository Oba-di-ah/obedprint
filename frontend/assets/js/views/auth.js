import { api, ApiError } from '../api.js';
import { setUser } from '../store.js';
import { html, field, busy, showErrors, clearErrors, formData, toast, $ } from '../lib.js';
import { navigate } from '../main.js';

function safeNext(n) { return typeof n === 'string' && n.startsWith('/') && !n.startsWith('//') ? n : '/account'; }

export async function renderLogin(root, { query, user }) {
  if (user?.type === 'customer') return navigate(safeNext(query.next));
  root.innerHTML = html`<div class="container section"><div class="card form-card"><h1>Log in</h1>
    <p class="muted">Use the phone number or email you registered with.</p>
    <form id="login" novalidate>
      ${field({ name: 'identifier', label: 'Phone number or email', required: true, autocomplete: 'username' })}
      ${field({ name: 'password', label: 'Password', type: 'password', required: true, autocomplete: 'current-password' })}
      <button class="btn btn-primary btn-block" type="submit">Log in</button>
    </form>
    <p class="center small">New here? <a href="#/register${query.next ? '?next=' + encodeURIComponent(query.next) : ''}">Create an account</a></p></div></div>`.s;
  const form = $('#login', root);
  form.addEventListener('submit', async (e) => {
    e.preventDefault(); clearErrors(form);
    const btn = $('button[type=submit]', form); busy(btn, true, 'Logging in');
    try { const r = await api.post('/auth/login', formData(form)); setUser(r.user); toast(`Welcome back, ${r.user.full_name.split(' ')[0]}.`, 'ok'); navigate(safeNext(query.next)); }
    catch (err) { if (err instanceof ApiError) showErrors(form, err); else throw err; } finally { busy(btn, false); }
  });
}

export async function renderRegister(root, { query, user }) {
  if (user?.type === 'customer') return navigate(safeNext(query.next));
  root.innerHTML = html`<div class="container section"><div class="card form-card"><h1>Create your account</h1>
    <p class="muted">An account lets you place orders, upload documents and track progress.</p>
    <form id="register" novalidate>
      ${field({ name: 'full_name', label: 'Full name', required: true, autocomplete: 'name' })}
      ${field({ name: 'phone', label: 'Phone number', type: 'tel', required: true, autocomplete: 'tel', hint: 'Used to log in and for the shop to contact you.' })}
      ${field({ name: 'email', label: 'Email (optional)', type: 'email', autocomplete: 'email' })}
      ${field({ name: 'password', label: 'Password', type: 'password', required: true, autocomplete: 'new-password', hint: 'At least 8 characters.' })}
      ${field({ name: 'password_confirm', label: 'Confirm password', type: 'password', required: true, autocomplete: 'new-password' })}
      <button class="btn btn-primary btn-block" type="submit">Create account</button>
    </form>
    <p class="center small">Already registered? <a href="#/login${query.next ? '?next=' + encodeURIComponent(query.next) : ''}">Log in</a></p></div></div>`.s;
  const form = $('#register', root);
  form.addEventListener('submit', async (e) => {
    e.preventDefault(); clearErrors(form);
    const btn = $('button[type=submit]', form); busy(btn, true, 'Creating account');
    try { const r = await api.post('/auth/register', formData(form)); setUser(r.user); toast('Account created. Welcome!', 'ok'); navigate(safeNext(query.next)); }
    catch (err) { if (err instanceof ApiError) showErrors(form, err); else throw err; } finally { busy(btn, false); }
  });
}
