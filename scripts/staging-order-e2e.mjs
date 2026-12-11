// STAGING ONLY. Places one synthetic order through the public edge functions exactly as the storefront does,
// verifies the whole chain, then removes every row it created and restores what it touched.
// Meta/TikTok server events are switched off on STAGING for the run and restored after (SMS and admin alerts are already disabled there).
const API = process.env.API, SVC = process.env.SVC;
if (!/staging\./.test(API)) { console.log('REFUSE: staging only'); process.exit(2); }
let bad = 0; const ok = (l, c, x = '') => { console.log(`${c ? 'PASS' : 'FAIL'}  ${l}${c ? '' : '  → ' + String(x).slice(0, 300)}`); if (!c) bad++; };
const H = (t) => ({ apikey: 'x', 'content-type': 'application/json', ...(t ? { authorization: `Bearer ${t}` } : {}) });
const rest = async (path, init = {}) => { const r = await fetch(`${API}/rest/v1/${path}`, { ...init, headers: { ...H(SVC), prefer: 'return=representation', ...(init.headers || {}) } }); const t = await r.text(); let j; try { j = JSON.parse(t); } catch {} return { s: r.status, j, t }; };
const fn = async (name, body, tok) => { const r = await fetch(`${API}/functions/v1/${name}`, { method: 'POST', headers: { ...H(tok), 'user-agent': 'Mozilla/5.0 (Linux; Android 13) E2E-STAGING' }, body: JSON.stringify(body) }); const t = await r.text(); let j; try { j = JSON.parse(t); } catch {} return { s: r.status, j, t }; };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const rnd = Math.floor(Math.random() * 9000000) + 1000000;
const phone = `0179${rnd}`, phone88 = '88' + phone;
let orderId = null, savedMeta = null, savedStock = null, product = null;

try {
  let r = await rest('site_settings?select=id,value&key=eq.meta_tracking_config');
  savedMeta = r.j?.[0];
  if (savedMeta) { const v = { ...savedMeta.value, server_capi_enabled: false, purchase_on_confirm_enabled: false }; r = await rest(`site_settings?id=eq.${savedMeta.id}`, { method: 'PATCH', body: JSON.stringify({ value: v }) }); ok('staging: server-side pixel events paused for the test', r.s < 300, r.t); }
  const tk = await rest('site_settings?select=id,value&key=eq.tiktok_tracking_config'); const tkOn = tk.j?.[0]?.value?.server_events_enabled || tk.j?.[0]?.value?.pixel_enabled; ok('tiktok events off on staging', !tkOn, JSON.stringify(tk.j?.[0]?.value).slice(0, 80));

  r = await rest('products?select=id,name,price,stock_quantity,is_active&is_active=eq.true&stock_quantity=gt.5&order=created_at.asc&limit=1');
  product = r.j?.[0]; ok('found an active in-stock product', !!product, r.t);
  savedStock = product.stock_quantity;

  const key = `e2e-${rnd}`;
  const payload = { name: 'E2E Test (staging)', phone, address: 'E2E Test House 1, Road 1, Dhanmondi, Dhaka', district: 'Dhaka', area: 'Dhanmondi', subtotal: 1, shipping_cost: 0, total: 1, shipping_zone: 'inside_dhaka',
    items: [{ product_id: product.id, product_name: product.name, product_price: product.price, quantity: 1 }], device_id: '8a1d2c3e-4f50-4a61-8b72-93a4b5c6d7e8', idempotency_key: key,
    attribution: { utm_source: 'facebook', utm_medium: 'paid', fbp: 'fb.1.1700000000.123456', fbc: null } };
  r = await fn('create-order-secure', payload);
  ok('create-order-secure succeeds', r.s === 200 && r.j?.success === true, `${r.s} ${r.t}`);
  orderId = r.j?.order_id; const orderNo = r.j?.order_number;
  ok('server recomputed total from DB price', Number(r.j?.order_total) >= Number(product.price), JSON.stringify(r.j)?.slice(0, 200));
  await sleep(4000); // background work runs after the response

  r = await rest(`orders?select=id,order_number,status,total,customer_phone,traffic_source,payment_method&id=eq.${orderId}`);
  const o = r.j?.[0]; ok('order row exists, pending, phone normalised, source = facebook', o && o.status === 'pending' && o.customer_phone === phone88 && o.traffic_source === 'facebook', JSON.stringify(o));
  r = await rest(`order_items?select=id,quantity,product_price&order_id=eq.${orderId}`); ok('order item saved', r.j?.length === 1, r.t);
  r = await rest(`products?select=stock_quantity&id=eq.${product.id}`); ok('stock decreased by 1 (background job)', r.j?.[0]?.stock_quantity === savedStock - 1, `${savedStock} → ${r.j?.[0]?.stock_quantity}`);
  r = await rest(`fraud_check_logs?select=action_taken&order_id=eq.${orderId}`); ok('fraud decision logged', r.j?.length >= 1, r.t);
  r = await rest(`customers?select=id,total_orders&phone=eq.${phone88}`); console.log(`info  customers row (created by check-courier-history in the original, not by order creation): ${r.j?.length}`);

  r = await fn('create-order-secure', payload); ok('retry with same idempotency key returns same order', r.j?.success && r.j?.order_id === orderId, r.t);
  r = await fn('track-order', { order_number: orderNo }); ok('track-order finds it for the customer', r.s === 200 && JSON.stringify(r.j).includes(orderNo), `${r.s} ${r.t.slice(0, 200)}`);
  r = await fn('track-order', { order_number: 'NC-NOPE-0' }); ok('track-order unknown number → empty list', Array.isArray(r.j?.orders) && r.j.orders.length === 0, r.t.slice(0, 200));

  r = await rest(`orders?id=eq.${orderId}`, { method: 'PATCH', body: JSON.stringify({ status: 'confirmed' }) }); ok('admin-style status change to confirmed', r.s < 300 && r.j?.[0]?.status === 'confirmed', r.t);
  await sleep(2500);
  r = await rest(`order_audit_history?select=id&order_id=eq.${orderId}`); console.log(`info  audit rows for the order: ${r.j?.length ?? r.s}`);
  r = await rest(`orders?select=status&id=eq.${orderId}`); ok('order stays confirmed', r.j?.[0]?.status === 'confirmed', r.t);
} catch (e) { ok('script ran without exception', false, e.stack || e); }
finally {
  // cleanup: everything this run created, then restore
  if (orderId) {
    for (const t of ['order_items', 'fraud_check_logs', 'order_notes', 'order_audit_history', 'tracking_event_logs', 'tracking_event_queue', 'sms_logs', 'webhook_logs']) await rest(`${t}?order_id=eq.${orderId}`, { method: 'DELETE' });
    await rest(`activity_logs?entity_id=eq.${orderId}`, { method: 'DELETE' });
    await rest(`orders?id=eq.${orderId}`, { method: 'DELETE' });
  }
  await rest(`customer_devices?phone=in.(${phone},${phone88})`, { method: 'DELETE' });
  await rest(`order_attempts?phone=in.(${phone},${phone88})`, { method: 'DELETE' });
  await rest(`visitor_attributions?customer_phone=in.(${phone},${phone88})`, { method: 'DELETE' });
  await rest(`customers?phone=eq.${phone88}`, { method: 'DELETE' });
  if (product && savedStock !== null) await rest(`products?id=eq.${product.id}`, { method: 'PATCH', body: JSON.stringify({ stock_quantity: savedStock }) });
  if (savedMeta) await rest(`site_settings?id=eq.${savedMeta.id}`, { method: 'PATCH', body: JSON.stringify({ value: savedMeta.value }) });
  const left = orderId ? (await rest(`orders?select=id&id=eq.${orderId}`)).j?.length : 0;
  console.log(`cleanup: test order rows left=${left}; settings and stock restored`);
}
process.exit(bad ? 1 : 0);
