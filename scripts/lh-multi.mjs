import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
const base = process.env.BASE || 'https://naturalcareltd.com';
for (const p of (process.env.PATHS || '/').split(',')) {
  try {
    execFileSync('npx', ['-y', 'lighthouse@12', base + p, '--form-factor=mobile', '--only-categories=performance', '--chrome-flags=--headless=new --no-sandbox', '--output=json', '--output-path=/tmp/lh.json', '--quiet'], { stdio: 'ignore', timeout: 240000 });
    const r = JSON.parse(fs.readFileSync('/tmp/lh.json')), a = r.audits;
    const m = (k) => a[k].displayValue;
    let lcpEl = '', ph = [];
    for (const t of a['largest-contentful-paint-element'].details?.items || []) for (const i of t.items || []) { if (i.node) lcpEl = (i.node.snippet || '').replace(/^.*?src="([^"]*)".*$/s, 'SRC $1'); if (i.phase) ph.push(`${i.phase}=${Math.round(i.timing)}ms`); }
    const bytes = a['total-byte-weight'].numericValue / 1024, reqs = a['network-requests'].details.items.length;
    const big = a['network-requests'].details.items.filter((x) => x.transferSize > 120000).map((x) => `${x.url.split('/').slice(-2).join('/').slice(0, 50)}:${Math.round(x.transferSize / 1024)}KB`);
    console.log(`PAGE ${p} score=${Math.round(r.categories.performance.score * 100)} FCP=${m('first-contentful-paint')} LCP=${m('largest-contentful-paint')} TBT=${m('total-blocking-time')} CLS=${m('cumulative-layout-shift')} SI=${m('speed-index')} reqs=${reqs} KB=${Math.round(bytes)}`);
    console.log(`  LCP-el ${lcpEl}`); console.log(`  phases ${ph.join(' ')}`); console.log(`  big ${big.join(' | ')}`);
    const ls = (a['layout-shifts']?.details?.items || []).slice(0, 4).map((x) => `${(x.node?.snippet || '').slice(0, 110)} score=${(x.score || 0).toFixed(3)}`);
    console.log(`  shifts ${ls.join(' || ')}`);
    const un = Object.entries(a).filter(([k, x]) => ['unused-javascript', 'uses-optimized-images', 'modern-image-formats', 'offscreen-images', 'render-blocking-resources', 'unminified-javascript'].includes(k) && x.score !== null && x.score < 0.9).map(([k, x]) => `${k}:${x.displayValue || ''}`);
    console.log(`  issues ${un.join(' ; ')}`);
  } catch (e) { console.log(`PAGE ${p} ERROR ${String(e.message).slice(0, 100)}`); }
}
