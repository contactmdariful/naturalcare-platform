import { chromium, devices } from 'playwright';
const base = process.env.BASE;
const b = await chromium.launch();
for (const p of process.env.PATHS.split(',')) {
  const ctx = await b.newContext({ ...devices['Pixel 7'] });
  const pg = await ctx.newPage();
  await pg.addInitScript(() => { window.__lcp = null; new PerformanceObserver((l) => { for (const e of l.getEntries()) window.__lcp = e.url || e.element?.tagName; }).observe({ type: 'largest-contentful-paint', buffered: true }); window.__add = []; new MutationObserver((ms) => { for (const m of ms) for (const n of m.addedNodes) if (n.nodeType === 1) { const r = n.getBoundingClientRect(); if (r.top < 120 && r.height > 8) window.__add.push(Math.round(performance.now()) + ' +' + n.tagName + '.' + String(n.className).slice(0, 60) + ' top=' + Math.round(r.top) + ' h=' + Math.round(r.height) + ' parent=' + (n.parentElement?.tagName || '') + '.' + String(n.parentElement?.className || '').slice(0, 30)); } }).observe(document, { childList: true, subtree: true }); window.__ls = []; new PerformanceObserver((l) => { for (const e of l.getEntries()) if (!e.hadRecentInput) window.__ls.push({ t: Math.round(e.startTime), v: +e.value.toFixed(3), s: (e.sources || []).map((x) => ({ n: (x.node?.className || x.node?.nodeName || '').toString().slice(0, 50), a: x.previousRect.y + '/' + x.previousRect.height, b: x.currentRect.y + '/' + x.currentRect.height })) }); }).observe({ type: 'layout-shift', buffered: true }); });
  await pg.goto(base + p, { waitUntil: 'networkidle' }).catch(() => {});
  await pg.waitForTimeout(2500);
  console.log('PAGE', p, JSON.stringify(await pg.evaluate(() => window.__ls)).slice(0, 1500));
  console.log('LCPURL', p, await pg.evaluate(() => window.__lcp));
  console.log('ADDED', p, JSON.stringify(await pg.evaluate(() => window.__add.slice(0, 14))));
  await ctx.close();
}
await b.close();
