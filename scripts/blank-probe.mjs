import { chromium, devices } from 'playwright';
const base = process.env.BASE;
const b = await chromium.launch();
for (const p of process.env.PATHS.split(',')) {
  const ctx = await b.newContext({ ...devices['Pixel 7'] });
  const pg = await ctx.newPage();
  const errs = [], bad = [];
  pg.on('pageerror', (e) => errs.push(String(e.message).slice(0, 220)));
  pg.on('console', (m) => { if (m.type() === 'error') errs.push('console: ' + m.text().slice(0, 200)); });
  pg.on('response', (r) => { if (r.status() >= 400) bad.push(r.status() + ' ' + r.url().slice(0, 110)); });
  const t0 = Date.now();
  await pg.goto(base + p, { waitUntil: 'domcontentloaded' }).catch((e) => errs.push('goto ' + e.message.slice(0, 100)));
  const marks = [];
  for (const s of [1, 3, 6, 10]) {
    await pg.waitForTimeout(s === 1 ? 1000 : (s - [1, 3, 6, 10][[1, 3, 6, 10].indexOf(s) - 1]) * 1000);
    marks.push(s + 's:' + (await pg.evaluate(() => (document.getElementById('root')?.innerText || '').trim().length + '/' + document.getElementById('root')?.children.length)));
  }
  console.log('PROBE', p, 'rootTextLen/children', marks.join(' '), 'errors', JSON.stringify(errs.slice(0, 6)), 'bad', JSON.stringify(bad.slice(0, 6)), 'url', pg.url().replace(base, ''));
  await ctx.close();
}
await b.close();
