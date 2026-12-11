// Read-only export of every object in the Supabase Storage buckets into ./objects/<bucket>/<path>
// (file mtime = original created_at). Uses SUPABASE_URL + SUPABASE_SERVICE_ROLE_KEY from the environment; prints names/counts only.
import { mkdirSync, writeFileSync, utimesSync } from 'node:fs';
import { dirname } from 'node:path';
const URL_ = process.env.SUPABASE_URL.replace(/\/$/, ''), KEY = process.env.SUPABASE_SERVICE_ROLE_KEY;
const H = { Authorization: `Bearer ${KEY}`, apikey: KEY };
const buckets = ['branding', 'customer-reviews', 'landing-images', 'product-images', 'site-assets', 'team-avatars'];
const list = async (b, prefix) => {
  const out = [];
  for (let offset = 0; ; offset += 100) {
    const r = await fetch(`${URL_}/storage/v1/object/list/${b}`, { method: 'POST', headers: { ...H, 'Content-Type': 'application/json' }, body: JSON.stringify({ prefix, limit: 100, offset, sortBy: { column: 'name', order: 'asc' } }) });
    if (!r.ok) throw new Error(`list ${b}/${prefix}: ${r.status}`);
    const page = await r.json();
    out.push(...page);
    if (page.length < 100) return out;
  }
};
let files = 0, bytes = 0;
const walk = async (b, prefix) => {
  for (const e of await list(b, prefix)) {
    const key = prefix ? `${prefix}/${e.name}` : e.name;
    if (e.id === null) { await walk(b, key); continue; }
    const r = await fetch(`${URL_}/storage/v1/object/${b}/${key.split('/').map(encodeURIComponent).join('/')}`, { headers: H });
    if (!r.ok) throw new Error(`download ${b}/${key}: ${r.status}`);
    const buf = Buffer.from(await r.arrayBuffer());
    const p = `objects/${b}/${key}`;
    mkdirSync(dirname(p), { recursive: true });
    writeFileSync(p, buf);
    const t = new Date(e.created_at || e.updated_at || Date.now());
    utimesSync(p, t, t);
    files++; bytes += buf.length;
    console.log(`ok ${b}/${key} ${buf.length}`);
  }
};
for (const b of buckets) await walk(b, '');
console.log(`TOTAL files=${files} bytes=${bytes}`);
