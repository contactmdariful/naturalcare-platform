// Real-browser smoke test. Tracking/pixels blocked so ad data stays clean.
import { chromium } from 'playwright';
const base = process.argv[2];
const paths = (process.argv[3] || '/').split(',');
const OWN = new URL(base).host;
const BLOCK_HOSTS = /(^|\.)(facebook\.(net|com)|fbcdn\.net|tiktok\.com|tiktokw\.us|byteoversea\.com|google-analytics\.com|googletagmanager\.com|analytics\.google\.com|doubleclick\.net|clarity\.ms|hotjar\.com)$/i;
const BLOCK_FN = /\/functions\/v1\/(tracking-ingest|visitor-attribution|log-access-event|meta-capi|tiktok-events-api|attribution)/i;
const isBlocked = (u) => { try { const x = new URL(u); return x.host !== OWN && (BLOCK_HOSTS.test(x.hostname) || BLOCK_FN.test(x.pathname)); } catch { return false; } };
const BLOCK = { test: isBlocked };
const browser = await chromium.launch();
let fail = 0;
for (const [label, vp] of [['mobile', { width: 390, height: 844 }], ['desktop', { width: 1366, height: 900 }]]) {
  const ctx = await browser.newContext({ viewport: vp, userAgent: 'NaturalCareSmokeTest/1.0 (+deploy check)' });
  await ctx.route('**/*', r => BLOCK.test(r.request().url()) ? r.abort() : r.continue());
  for (const p of paths) {
    const page = await ctx.newPage();
    const errs = [], bad = [];
    page.on('pageerror', e => errs.push(String(e.message).slice(0, 160)));
    page.on('console', m => { if (m.type() === 'error') errs.push(m.text().slice(0, 160)); });
    page.on('response', r => { const u = r.url(); if (r.status() >= 400 && !BLOCK.test(u)) bad.push(`${r.status()} ${u.replace(/\?.*/, '').slice(0, 120)}`); });
    const t0 = Date.now();
    try { await page.goto(base + p, { waitUntil: 'networkidle', timeout: 45000 }); } catch (e) { errs.push('goto: ' + e.message.slice(0, 120)); }
    await page.waitForTimeout(2500);
    const info = await page.evaluate(() => ({
      title: document.title,
      h1: [...document.querySelectorAll('h1,h2')].slice(0, 3).map(e => e.innerText.trim().slice(0, 60)),
      textLen: document.body.innerText.length,
      imgs: [...document.images].length,
      brokenImgs: [...document.images].filter(i => i.complete && i.naturalWidth === 0 && i.src && !i.src.startsWith('data:')).map(i => i.src.slice(0, 100)).slice(0, 5),
      prices: (document.body.innerText.match(/৳\s?[\d,০-৯]+|Tk\.?\s?[\d,]+/g) || []).length,
      buttons: document.querySelectorAll('button').length,
    }));
    const ok = info.textLen > 200 && !errs.some(e => /goto:/.test(e));
    if (!ok) fail = 1;
    console.log(`${ok ? 'OK  ' : 'FAIL'} [${label}] ${p} ${Date.now() - t0}ms | title="${info.title}" | headings=${JSON.stringify(info.h1)} | text=${info.textLen} imgs=${info.imgs} prices=${info.prices} buttons=${info.buttons}`);
    if (info.brokenImgs.length) console.log('     broken images:', info.brokenImgs.join(' | '));
    if (bad.length) console.log('     failed requests:', [...new Set(bad)].slice(0, 8).join(' | '));
    if (errs.length) console.log('     console errors:', [...new Set(errs)].slice(0, 6).join(' | '));
    await page.screenshot({ path: `shots/${label}${p.replace(/\W+/g, '_') || '_home'}.png`, fullPage: false });
    await page.close();
  }
  await ctx.close();
}
await browser.close();
process.exit(fail);
