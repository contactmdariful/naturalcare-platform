import { chromium, devices } from 'playwright';
const base = process.env.BASE;
const b = await chromium.launch();
for (const p of process.env.PATHS.split(',')) {
  const ctx = await b.newContext({ ...devices['Pixel 7'] });
  const pg = await ctx.newPage();
  await pg.goto(base + p, { waitUntil: 'networkidle' }).catch(() => {});
  const H = await pg.evaluate(() => document.body.scrollHeight);
  for (let y = 0; y < H; y += 500) { await pg.evaluate((v) => window.scrollTo(0, v), y); await pg.waitForTimeout(250); }
  await pg.waitForTimeout(1500);
  const info = await pg.evaluate(() => {
    const btn = document.querySelector('.vtap-btn');
    const hand = document.querySelector('.vtap-hand');
    return {
      btn: document.querySelectorAll('.vtap-btn').length, hand: document.querySelectorAll('.vtap-hand').length,
      btnAnim: btn ? getComputedStyle(btn).animationName : null, handAnim: hand ? getComputedStyle(hand).animationName : null,
      iframes: [...document.querySelectorAll('iframe')].map((f) => f.src.slice(0, 60)), videos: document.querySelectorAll('video').length,
      luxHand: !!document.querySelector('button[aria-label*="ভিডিও"] svg'),
    };
  });
  console.log('PROBE', p, JSON.stringify(info));
  await ctx.close();
}
await b.close();
