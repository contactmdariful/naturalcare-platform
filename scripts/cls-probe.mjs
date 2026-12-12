import { chromium, devices } from 'playwright';
const base = process.env.BASE;
const b = await chromium.launch();
for (const p of process.env.PATHS.split(',')) {
  const ctx = await b.newContext({ ...devices['Pixel 7'] });
  const pg = await ctx.newPage();
  await pg.addInitScript(() => { window.__ls = []; new PerformanceObserver((l) => { for (const e of l.getEntries()) if (!e.hadRecentInput) window.__ls.push({ t: Math.round(e.startTime), v: +e.value.toFixed(3), s: (e.sources || []).map((x) => ({ n: (x.node?.className || x.node?.nodeName || '').toString().slice(0, 50), a: x.previousRect.y + '/' + x.previousRect.height, b: x.currentRect.y + '/' + x.currentRect.height })) }); }).observe({ type: 'layout-shift', buffered: true }); });
  await pg.goto(base + p, { waitUntil: 'networkidle' }).catch(() => {});
  await pg.waitForTimeout(2500);
  console.log('PAGE', p, JSON.stringify(await pg.evaluate(() => window.__ls)).slice(0, 1500));
  await ctx.close();
}
await b.close();
