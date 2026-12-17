import { chromium, devices } from 'playwright';
const base = process.env.BASE;
const b = await chromium.launch();
for (const p of process.env.PATHS.split(',')) {
  const ctx = await b.newContext({ ...devices['Pixel 7'] });
  const pg = await ctx.newPage();
  const cdp = await ctx.newCDPSession(pg);
  await cdp.send('Network.emulateNetworkConditions', { offline: false, latency: 150, downloadThroughput: 200 * 1024, uploadThroughput: 100 * 1024 }); // ~1.6 Mbps slow 4G
  const rows = [];
  pg.on('response', async (r) => { const u = r.url(); if (/\/assets\//.test(u)) { const h = r.headers(); rows.push(`${u.split('/').pop()} ${h['content-encoding'] || 'raw'} cc=${(h['cache-control'] || '-').slice(0, 40)} len=${h['content-length'] || '?'}`); } });
  const t0 = Date.now();
  await pg.goto(base + p, { waitUntil: 'domcontentloaded' }).catch(() => {});
  await pg.waitForFunction(() => (document.getElementById('root')?.innerText || '').trim().length > 20, null, { timeout: 40000 }).catch(() => {});
  console.log('PROBE', p, 'first-content ms', Date.now() - t0, 'assets', rows.length);
  rows.slice(0, 40).forEach((x) => console.log('ASSET', x));
  await ctx.close();
}
await b.close();
