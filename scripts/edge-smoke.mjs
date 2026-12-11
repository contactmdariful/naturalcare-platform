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

const failed = results.filter((x) => !x).length;
console.log(`\n${results.length - failed}/${results.length} checks passed`);
process.exit(failed ? 1 : 0);
