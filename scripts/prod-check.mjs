// Anonymous, read-only checks of the live site (no tokens, no writes).
const B = process.env.BASE; let bad = 0;
const ok = (l, c, x = '') => { console.log(`${c ? 'PASS' : 'FAIL'}  ${l}${c ? '' : '  → ' + x}`); if (!c) bad++; };
const j = async (p, i = {}) => { const r = await fetch(B + p, { ...i, headers: { apikey: 'x', 'content-type': 'application/json', ...(i.headers || {}) } }); const t = await r.text(); let d; try { d = JSON.parse(t); } catch {} return { s: r.status, d, t, h: r.headers }; };
let r = await j('/api/rest/v1/tracking_config_public?select=config');
const cfg = r.d?.[0]?.config || {};
ok('public tracking config readable', r.s === 200 && !!r.d?.[0], `${r.s} ${r.t.slice(0, 120)}`);
console.log('config keys:', JSON.stringify(Object.fromEntries(Object.entries(cfg).map(([k, v]) => [k, typeof v === 'object' && v ? Object.keys(v) : (v === null || v === '' ? 'empty' : 'set')]))).slice(0, 700));
r = await j('/api/rest/v1/products?select=id,name,price&is_active=eq.true&limit=5');
ok('products readable', r.s === 200 && r.d?.length > 0, `${r.s} ${r.t.slice(0, 100)}`);
r = await j('/api/rest/v1/orders?select=id&limit=1');
ok('orders hidden from anonymous', r.s === 200 && r.d?.length === 0 || r.s === 401 || r.s === 403, `${r.s} ${r.t.slice(0, 100)}`);
r = await j('/api/functions/v1/generate-sitemap', { method: 'GET' });
ok('sitemap function', r.s === 200 && r.t.includes('<urlset'), String(r.s));
r = await j('/api/functions/v1/track-order', { method: 'POST', body: JSON.stringify({ order_number: 'NO-SUCH-0' }) });
ok('track-order unknown', r.s === 200 && Array.isArray(r.d?.orders), `${r.s} ${r.t.slice(0, 100)}`);
r = await j('/api/functions/v1/meta-capi', { method: 'OPTIONS' });
ok('meta-capi CORS', r.s === 200, String(r.s));
for (const fn of ['pathao-webhook', 'courier-webhook']) { r = await j(`/api/functions/v1/${fn}`, { method: 'POST', body: '{}' }); ok(`${fn} rejects unsigned call`, [400, 401, 403].includes(r.s), `${r.s} ${r.t.slice(0, 100)}`); }
r = await j('/api/rest/v1/product_images?select=url&limit=1'); const u = r.d?.[0]?.url;
const g = u ? await fetch(u) : { status: 0, headers: new Headers() };
ok('product image served from own domain', g.status === 200 && /^image\//.test(g.headers.get('content-type') || '') && u.startsWith(B), `${g.status} ${(u || '').slice(0, 80)}`);
for (const p of ['/', '/checkout', '/robots.txt', '/sitemap.xml']) { r = await j(p, { method: 'GET', headers: { accept: 'text/html' } }); ok(`GET ${p}`, r.s === 200, String(r.s)); }
process.exit(bad ? 1 : 0);
