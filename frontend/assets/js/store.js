// Application state: session user, public config and the shopping cart (cart persisted in localStorage).
import { api, setCsrf } from './api.js';
import { setCurrency } from './lib.js';

const listeners = new Set();
export const state = { user: null, config: null, cart: [] };
export const subscribe = (fn) => { listeners.add(fn); return () => listeners.delete(fn); };
const emit = () => listeners.forEach((f) => f());

export async function loadConfig() {
  state.config = await api.get('/config');
  setCurrency(state.config.settings.currency_symbol);
  return state.config;
}
export async function loadSession() {
  const me = await api.get('/auth/me');
  setCsrf(me.csrf); state.user = me.user; emit();
  return state.user;
}
export function setUser(user) { state.user = user; emit(); }

const KEY = 'obedprint.cart.v1';
try { const c = JSON.parse(localStorage.getItem(KEY) || '[]'); if (Array.isArray(c)) state.cart = c.filter((i) => Number.isInteger(i.product_id) && Number.isInteger(i.quantity) && i.quantity > 0).slice(0, 60); } catch { state.cart = []; }
function saveCart() { try { localStorage.setItem(KEY, JSON.stringify(state.cart)); } catch { /* storage unavailable */ } emit(); }
export const cartCount = () => state.cart.reduce((n, i) => n + i.quantity, 0);
export function addToCart(p, qty = 1) {
  const max = Number(p.stock_qty) || 0;
  const line = state.cart.find((i) => i.product_id === p.product_id);
  const next = Math.min((line?.quantity || 0) + qty, Math.max(max, 1));
  if (line) { line.quantity = next; line.stock_qty = max; line.unit_price = p.unit_price; line.name = p.product_name; }
  else state.cart.push({ product_id: p.product_id, name: p.product_name, unit_price: p.unit_price, stock_qty: max, quantity: next });
  saveCart();
}
export function setCartQty(id, qty) { const l = state.cart.find((i) => i.product_id === id); if (l) { l.quantity = Math.max(1, Math.min(qty, l.stock_qty || 1000)); saveCart(); } }
export function removeFromCart(id) { state.cart = state.cart.filter((i) => i.product_id !== id); saveCart(); }
export function clearCart() { state.cart = []; saveCart(); }
export function replaceCart(items) { state.cart = items; saveCart(); }
