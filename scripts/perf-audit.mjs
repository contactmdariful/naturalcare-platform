import { chromium, devices } from 'playwright';
const base = process.env.BASE, paths = process.argv[2].split(',');
const b = await chromium.launch();
const kb = (n) => Math.round(n / 1024);
for (const p of paths) {
  const ctx = await b.newContext({ ...devices['Pixel 7'] });
  await ctx.route('**/*', (r) => (/(facebook\.(net|com)|tiktok|google-analytics|googletagmanager|doubleclick)/i.test(r.request().url()) ? r.abort() : r.continue()));
  const pg = await ctx.newPage(); const reqs = [];
  pg.on('requestfinished', async (rq) => { const rs = await rq.response(); if (!rs) return; const h = await rs.allHeaders().catch(() => ({})); const t = rq.timing(); reqs.push({ u: rq.url().replace(base, ''), type: rq.resourceType(), s: rs.status(), enc: h['content-encoding'] || '-', cc: h['cache-control'] || '-', len: +(h['content-length'] || 0), ttfb: Math.round(t.responseStart - t.requestStart), dur: Math.round(t.responseEnd - t.startTime) }); });
  const t0 = Date.now();
  await pg.goto(base + p, { waitUntil: 'load', timeout: 60000 }).catch(() => {});
  const load = Date.now() - t0;
  await pg.waitForLoadState('networkidle').catch(() => {});
  const idle = Date.now() - t0;
  const m = await pg.evaluate(() => { const n = performance.getEntriesByType('navigation')[0]; const lcp = performance.getEntriesByType('largest-contentful-paint').pop(); const fcp = performance.getEntriesByName('first-contentful-paint')[0]; return { ttfb: Math.round(n.responseStart), dcl: Math.round(n.domContentLoadedEventEnd), fcp: fcp && Math.round(fcp.startTime) }; });
  const tot = reqs.reduce((a, r) => a + r.len, 0);
  console.log(`\n== ${p}  load=${load}ms idle=${idle}ms ttfb=${m.ttfb} fcp=${m.fcp} requests=${reqs.length} transferred~${kb(tot)}KB`);
  const api = reqs.filter((r) => r.u.startsWith('/api')).sort((a, c) => c.dur - a.dur);
  console.log(' api calls:', api.length, ' slowest:'); api.slice(0, 6).forEach((r) => console.log(`   ${r.dur}ms ttfb=${r.ttfb} ${r.s} ${r.u.slice(0, 110)}`));
  const dup = {}; api.forEach((r) => { const k = r.u.split('?')[0]; dup[k] = (dup[k] || 0) + 1; });
  console.log(' repeated api endpoints:', Object.entries(dup).filter(([, c]) => c > 1).map(([k, c]) => `${k}×${c}`).join(' ') || 'none');
  const big = reqs.filter((r) => !r.u.startsWith('/api')).sort((a, c) => c.len - a.len).slice(0, 5);
  console.log(' biggest static:'); big.forEach((r) => console.log(`   ${kb(r.len)}KB ${r.type} enc=${r.enc} cc=${r.cc.slice(0, 40)} ${r.u.slice(0, 80)}`));
  const nocache = reqs.filter((r) => !r.u.startsWith('/api') && ['script', 'stylesheet', 'image', 'font'].includes(r.type) && (r.cc === '-' || /no-cache|max-age=0/.test(r.cc))).length;
  const noenc = reqs.filter((r) => ['script', 'stylesheet', 'document'].includes(r.type) && r.enc === '-' && r.len > 2000).map((r) => r.u.slice(0, 60));
  console.log(` static w/o cache headers: ${nocache}; uncompressed js/css/html: ${noenc.length} ${noenc.slice(0, 3).join(' ')}`);
  await ctx.close();
}
await b.close();
