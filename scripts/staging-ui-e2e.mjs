// STAGING ONLY. Real browser: opens each landing page, fills the on-page checkout like a customer, submits, and checks the thank-you page,
// the created order and the tracking calls. Removes all rows it created and restores the settings it paused (server-side pixel events).
import { chromium, devices } from 'playwright';
const BASE = process.env.BASE, SVC = process.env.SVC, API = `${BASE}/api`;
if (!/staging\./.test(BASE)) { console.log('REFUSE'); process.exit(2); }
let bad = 0; const ok = (l, c, x = '') => { console.log(`${c ? 'PASS' : 'FAIL'}  ${l}${c ? '' : '  → ' + String(x).slice(0, 400)}`); if (!c) bad++; };
const rest = async (p, init = {}) => { const r = await fetch(`${API}/rest/v1/${p}`, { ...init, headers: { apikey: 'x', authorization: `Bearer ${SVC}`, 'content-type': 'application/json', prefer: 'return=representation' } }); const t = await r.text(); let j; try { j = JSON.parse(t); } catch {} return { s: r.status, j, t }; };
const pages = (process.argv[2] || '/lx/ultrahot').split(',');
const phones = [];
const ADBLOCK = process.env.ADBLOCK === '1'; // simulate an ad-blocker that kills every request whose URL mentions tiktok/facebook/pixel
if (ADBLOCK) console.log('info  ad-blocker simulation ON');
const sm = (await rest('site_settings?select=id,value&key=eq.meta_tracking_config')).j?.[0];
if (sm) await rest(`site_settings?id=eq.${sm.id}`, { method: 'PATCH', body: JSON.stringify({ value: { ...sm.value, server_capi_enabled: false, purchase_on_confirm_enabled: false } }) });
const prod = (await rest('products?select=id,stock_quantity&is_active=eq.true&order=created_at.asc&limit=50')).j || [];
const stock0 = Object.fromEntries(prod.map((p) => [p.id, p.stock_quantity]));
const b = await chromium.launch();
try {
  for (const [i, p] of pages.entries()) {
    const phone = `0179${Math.floor(Math.random() * 9000000) + 1000000}`; phones.push(phone);
    const ctx = await b.newContext({ ...devices['Pixel 7'] });
    await ctx.route('**/*', (r) => (ADBLOCK && /tiktok|fbevents|pixel|facebook|analytics|gtag|gtm/i.test(r.request().url()) ? r.abort() : /^https?:\/\/([^/]*\.)?(facebook\.(net|com)|tiktok\.com|tiktokcdn\.com|google-analytics\.com|googletagmanager\.com|doubleclick\.net)\//i.test(r.request().url()) ? r.abort() : r.continue()));
    const pg = await ctx.newPage(); const calls = []; const errs = [];
    pg.on('requestfailed', (r) => { if (!/facebook|tiktok|google|doubleclick/i.test(r.url())) errs.push('reqfail ' + r.url().slice(-60)); });
    pg.on('console', (m) => { if (m.type() === 'error' && !/ERR_FAILED/.test(m.text())) errs.push('console: ' + m.text().slice(0, 140)); });
    pg.on('response', async (r) => { const u = r.url(); if (u.includes('/functions/v1/')) calls.push(`${u.split('/functions/v1/')[1].split('?')[0]}:${r.status()}`); if (r.status() >= 500) errs.push(`${r.status()} ${u.slice(-70)}`); });
    pg.on('pageerror', (e) => errs.push('js: ' + e.message.slice(0, 120)));
    await pg.goto(BASE + p, { waitUntil: 'networkidle', timeout: 60000 }).catch(() => {});
    let navs = 0; pg.on('framenavigated', (f) => { if (f === pg.mainFrame()) navs++; });
    for (let y = 0; y < 30; y++) { await pg.evaluate((n) => window.scrollTo(0, n * 600), y).catch(() => {}); await pg.waitForTimeout(250); }
    console.log(`info  ${p}: main-frame navigations=${navs}`);
    const form = pg.locator('form:has(input[type=tel]), form:has(input[inputmode=tel]), form:has(input[inputmode=numeric])').first();
    const visible = await form.count();
    if (!visible) { console.log('info  url:', pg.url(), 'title:', await pg.title(), 'body:', (await pg.locator('body').innerText().catch(()=> '')).replace(/\s+/g,' ').slice(0,300), 'errs:', errs.join(' | ')); console.log('info  inputs on page:', JSON.stringify(await pg.evaluate(() => [...document.querySelectorAll('input,textarea,form')].slice(0, 12).map((e) => e.tagName + ':' + (e.type || '') + ':' + (e.placeholder || e.id || ''))))); ok(`${p}: checkout form present`, false, 'no form with phone input'); await ctx.close(); continue; }
    await form.scrollIntoViewIfNeeded();
    await form.locator('input[type=text], input:not([type])').first().fill('E2E Test (staging)').catch(() => {});
    await form.locator('input[type=tel], input[inputmode=tel], input[inputmode=numeric]').first().fill(phone);
    const ta = form.locator('textarea').first(); if (await ta.count()) await ta.fill('E2E Test House 1, Road 1, Dhanmondi, Dhaka').catch(() => {});
    // optional dropdowns (district/area/size) → pick first real option
    for (const s of await form.locator('select').all()) { const opts = await s.locator('option').all(); if (opts.length > 1) await s.selectOption({ index: 1 }).catch(() => {}); }
    await pg.waitForTimeout(800);
    const btn = form.locator('button[type=submit]').first();
    console.log(`info  ${p}: forms=${await pg.locator('form').count()} matched-form submit buttons=${await form.locator('button[type=submit]').count()} text=${JSON.stringify(await btn.innerText().catch(() => null))} disabled=${await btn.isDisabled().catch(() => null)} inputs=${JSON.stringify(await form.locator('input,select,textarea').evaluateAll((a) => a.map((e) => `${e.tagName}:${e.type}:${e.placeholder || e.name || ''}:${e.required ? 'req' : ''}:${(e.value || '').slice(0, 12)}`)))}`);
    await btn.click({ timeout: 10000, force: true }).catch((e) => errs.push('click: ' + e.message.replace(/\s+/g, ' ').slice(-700)));
    await pg.waitForURL(/order-success|thanks|payment/, { timeout: 30000 }).catch(() => {});
    await pg.waitForTimeout(3500);
    const url = pg.url(); const body = (await pg.locator('body').innerText()).replace(/\s+/g, ' ');
    const placed = /order-success|thanks/.test(url);
    ok(`${p}: order placed → thank-you page`, placed, `${url} | ${body.slice(0, 200)}`);
    const o = (await rest(`orders?select=id,order_number,status,total,traffic_source,customer_phone&customer_phone=eq.88${phone}`)).j?.[0];
    ok(`${p}: order exists in DB (pending)`, !!o && o.status === 'pending', JSON.stringify(o));
    ok(`${p}: order-success page shows the order number`, !!o && body.includes(o.order_number), body.slice(0, 160));
    console.log(`info  ${p}: function calls: ${[...new Set(calls)].join(', ')}`);
    ok(`${p}: no 5xx / JS errors`, errs.length === 0, errs.join(' | '));
    await ctx.close();
  }
} finally {
  await b.close();
  for (const ph of phones) {
    const o = (await rest(`orders?select=id&customer_phone=eq.88${ph}`)).j || [];
    for (const x of o) {
      for (const t of ['order_items', 'fraud_check_logs', 'order_notes', 'order_audit_history', 'tracking_event_logs', 'tracking_event_queue', 'sms_logs', 'webhook_logs']) await rest(`${t}?order_id=eq.${x.id}`, { method: 'DELETE' });
      await rest(`activity_logs?entity_id=eq.${x.id}`, { method: 'DELETE' }); await rest(`orders?id=eq.${x.id}`, { method: 'DELETE' });
    }
    for (const t of ['customer_devices', 'order_attempts']) await rest(`${t}?phone=in.(${ph},88${ph})`, { method: 'DELETE' });
    await rest(`visitor_attributions?customer_phone=in.(${ph},88${ph})`, { method: 'DELETE' }); await rest(`customers?phone=eq.88${ph}`, { method: 'DELETE' });
    await rest(`abandoned_checkouts?phone=in.(${ph},88${ph})`, { method: 'DELETE' });
  }
  for (const [id, q] of Object.entries(stock0)) await rest(`products?id=eq.${id}`, { method: 'PATCH', body: JSON.stringify({ stock_quantity: q }) });
  if (sm) await rest(`site_settings?id=eq.${sm.id}`, { method: 'PATCH', body: JSON.stringify({ value: sm.value }) });
  console.log('cleanup done (test orders removed, stock and settings restored)');
}
process.exit(bad ? 1 : 0);
