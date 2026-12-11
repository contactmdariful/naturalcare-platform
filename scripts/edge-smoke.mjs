// Read-only smoke checks for the ported edge functions (staging). Never prints tokens.
const BASE = process.env.BASE, SVC = process.env.SVC;
const results = [];
async function call(name, { method = 'POST', body, token, headers = {} } = {}) {
  const h = { 'content-type': 'application/json', apikey: 'x', ...headers };
  if (token) h.authorization = `Bearer ${token}`;
  const r = await fetch(`${BASE}/${name}`, { method, headers: h, body: body === undefined ? undefined : JSON.stringify(body) });
  const text = await r.text(); let json = null; try { json = JSON.parse(text); } catch {}
  return { status: r.status, json, text, headers: r.headers };
}
function check(label, ok, extra = '') { results.push(ok); console.log(`${ok ? 'PASS' : 'FAIL'}  ${label}${ok ? '' : '  → ' + extra}`); }
const NIL = '00000000-0000-4000-8000-000000000000';

let r = await call('generate-sitemap', { method: 'GET' });
check('generate-sitemap returns XML', r.status === 200 && r.text.includes('<urlset') && r.text.includes('naturalcareltd.com'), `${r.status} ${r.text.slice(0, 120)}`);

r = await call('create-order-secure', { method: 'OPTIONS' });
check('CORS preflight answers 200 with allow-origin', r.status === 200 && r.headers.get('access-control-allow-origin') === '*', String(r.status));

r = await call('does-not-exist', { body: {} });
check('unknown function → 404', r.status === 404, String(r.status));

r = await call('checkout-guard', { body: { phone: '01700000001' } });
check('checkout-guard answers success', r.status === 200 && r.json?.success === true, `${r.status} ${r.text.slice(0, 160)}`);

r = await call('track-order', { body: { order_number: 'NO-SUCH-ORDER-0' } });
check('track-order unknown order → empty list', r.status === 200 && Array.isArray(r.json?.orders) && r.json.orders.length === 0, `${r.status} ${r.text.slice(0, 160)}`);

for (const fn of ['attribution-quality-scan', 'sync-courier-status', 'meta-purchase-confirm', 'tiktok-purchase-confirm', 'webhook-replay', 'lookup-attribution', 'attribution-match', 'manage-user-roles', 'pathao-admin', 'low-stock-notification']) {
  r = await call(fn, { body: { action: 'list', order_id: NIL } });
  check(`${fn} rejects anonymous callers`, r.status === 401 || r.status === 403, `${r.status} ${r.text.slice(0, 120)}`);
}

r = await call('attribution-recovery', { body: { order_id: NIL }, token: SVC });
check('attribution-recovery (service) unknown order → 404', r.status === 404, `${r.status} ${r.text.slice(0, 160)}`);

r = await call('meta-purchase-confirm', { body: { order_id: NIL }, token: SVC });
check('meta-purchase-confirm (service) unknown order → 404', r.status === 404, `${r.status} ${r.text.slice(0, 160)}`);

r = await call('tracking-ingest', { body: { type: 'bogus' } });
check('tracking-ingest rejects invalid payload', r.status === 400, `${r.status} ${r.text.slice(0, 160)}`);

r = await call('uddoktapay', { body: { action: 'webhook' } });
check('uddoktapay webhook without key is refused', [400, 401].includes(r.status), `${r.status} ${r.text.slice(0, 160)}`);


// ---- Storage API (same shapes storage-js uses) ----
const API = BASE.replace(/\/functions\/v1\/?$/, '');
const st = (path, init = {}) => fetch(`${API}/storage/v1/${path}`, { ...init, headers: { apikey: 'x', ...(init.headers || {}) } });
const svc = { authorization: `Bearer ${SVC}` };
{
  let x = await st('object/public/does-not-exist/a.png');
  check('storage: unknown bucket → 400', x.status === 400, String(x.status));
  x = await st('object/product-images/_smoke/anon.png', { method: 'POST', body: 'abc' });
  check('storage: anonymous upload refused', x.status === 403, String(x.status));
  x = await st('object/list/product-images', { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ prefix: '', limit: 5 }) });
  check('storage: anonymous list sees nothing', x.status === 200 && (await x.json()).length === 0, String(x.status));

  // a migrated object: public URL + signed URL both serve the image
  const pi = await (await fetch(`${API}/rest/v1/product_images?select=url&limit=1`, { headers: { apikey: 'x' } })).json();
  const url = pi?.[0]?.url;
  x = url ? await fetch(url) : { status: 0, headers: new Headers() };
  check('storage: migrated product image served from our own URL', x.status === 200 && /^image\//.test(x.headers.get('content-type') || ''), `${x.status} ${(url || '').slice(0, 90)}`);

  x = await st('object/list/product-images', { method: 'POST', headers: { ...svc, 'content-type': 'application/json' }, body: JSON.stringify({ prefix: '', limit: 100 }) });
  const l = x.status === 200 ? await x.json() : [];
  check('storage: service list of product-images returns migrated files', l.length >= 13, `${x.status} n=${l.length}`);
  const first = l.find((f) => f.id);
  if (first) {
    x = await st(`object/sign/product-images/${first.name}`, { method: 'POST', headers: { ...svc, 'content-type': 'application/json' }, body: JSON.stringify({ expiresIn: 120 }) });
    const sj = x.status === 200 ? await x.json() : {};
    const g = sj.signedURL ? await fetch(`${API}/storage/v1${sj.signedURL}`) : { status: 0 };
    check('storage: signed URL serves the object', g.status === 200, `${x.status}/${g.status}`);
  }

  // real multipart upload as the patched frontend sends it (backendFetch gives the part a name), then read + delete
  const fd = new FormData();
  fd.append('cacheControl', '3600');
  fd.append('file', new Blob([Buffer.from('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7', 'base64')], { type: 'image/gif' }), '_smoke.gif');
  x = await st('object/product-images/_smoke/probe.gif', { method: 'POST', headers: { ...svc, 'x-upsert': 'true' }, body: fd });
  const up = x.status === 200;
  check('storage: multipart upload (storage-js shape)', up, `${x.status} ${(await x.text()).slice(0, 700)}`);
  if (up) {
    const pub = await fetch(`${API}/storage/v1/object/public/product-images/_smoke/probe.gif`);
    check('storage: uploaded file readable', pub.status === 200 && pub.headers.get('content-type') === 'image/gif', String(pub.status));
    x = await st('object/product-images', { method: 'DELETE', headers: { ...svc, 'content-type': 'application/json' }, body: JSON.stringify({ prefixes: ['_smoke/probe.gif'] }) });
    check('storage: remove uploaded probe', x.status === 200 && (await x.json()).length === 1, String(x.status));
  }
}

const failed = results.filter((x) => !x).length;
console.log(`\n${results.length - failed}/${results.length} checks passed`);
process.exit(failed ? 1 : 0);
