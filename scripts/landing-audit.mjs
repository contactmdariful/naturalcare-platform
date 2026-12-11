// Opens each page in a real browser, scrolls through it, and reports broken images, failed media/requests. Read-only (no clicks).
import { chromium } from 'playwright';
const base = process.env.BASE, paths = process.argv[2].split(',');
const SKIP = /(facebook\.(net|com)|fbcdn|tiktok|google-analytics|googletagmanager|doubleclick|clarity\.ms|youtube|ytimg|vimeo|fonts\.g)/i;
const b = await chromium.launch(); let bad = 0;
for (const p of paths) for (const vp of [{ width: 390, height: 844 }, { width: 1366, height: 800 }]) {
  const ctx = await b.newContext({ viewport: vp }); const pg = await ctx.newPage(); const fails = [];
  await ctx.route('**/*', (r) => (/(facebook\.(net|com)|tiktok|google-analytics|googletagmanager|doubleclick)/i.test(r.request().url()) && !r.request().url().includes(new URL(base).host) ? r.abort() : r.continue()));
  pg.on('response', (r) => { if (r.status() >= 400 && !SKIP.test(r.url())) fails.push(`${r.status()} ${r.url().replace(base, '').slice(0, 100)}`); });
  await pg.goto(base + p, { waitUntil: 'networkidle', timeout: 60000 }).catch(() => {});
  for (let y = 0; y < 14; y++) { await pg.evaluate((n) => window.scrollTo(0, n * 700), y); await pg.waitForTimeout(350); }
  await pg.waitForTimeout(1500);
  const r = await pg.evaluate(() => ({
    imgs: document.images.length,
    broken: [...document.images].filter((i) => i.complete && i.naturalWidth === 0 && i.src && !i.src.startsWith('data:')).map((i) => i.src.slice(-90)),
    videos: [...document.querySelectorAll('video')].map((v) => ({ err: v.error ? v.error.code : 0, src: (v.currentSrc || v.src || '').slice(-60), ready: v.readyState })),
    iframes: document.querySelectorAll('iframe').length, text: document.body.innerText.length }));
  const vbad = r.videos.filter((v) => v.err);
  const ok = !r.broken.length && !vbad.length && !fails.length && r.text > 100;
  if (!ok) bad++;
  console.log(`${ok ? 'OK  ' : 'FAIL'} ${p} [${vp.width}] imgs=${r.imgs} videos=${r.videos.length} iframes=${r.iframes} text=${r.text}`);
  if (r.broken.length) console.log('     broken imgs:', [...new Set(r.broken)].join(' | '));
  if (vbad.length) console.log('     broken videos:', JSON.stringify(vbad));
  if (fails.length) console.log('     failed requests:', [...new Set(fails)].slice(0, 8).join(' | '));
  await ctx.close();
}
await b.close(); process.exit(bad ? 1 : 0);
