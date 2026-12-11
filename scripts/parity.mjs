// Parity test: run the SAME supabase-js query chains (same library version
// the frontend ships) against Supabase and against the Laravel backend, and
// diff the results ({data, error.code, count}).
//
// env: SUPABASE_URL, SUPABASE_ANON_KEY, SUPABASE_SERVICE_KEY,
//      LARAVEL_URL (e.g. https://staging.naturalcareltd.com/api), LARAVEL_SERVICE_KEY,
//      SCHEMA_JSON (path to api/database/supabase/schema.json), ONLY (optional regex on case name)
import { createClient } from '@supabase/supabase-js';
import fs from 'node:fs';

const env = process.env;
const opts = { auth: { persistSession: false, autoRefreshToken: false } };
const clients = {
  supabase: {
    anon: createClient(env.SUPABASE_URL, env.SUPABASE_ANON_KEY, opts),
    service: createClient(env.SUPABASE_URL, env.SUPABASE_SERVICE_KEY, opts),
  },
  laravel: {
    // the frontend's own anon key works against Laravel unchanged
    anon: createClient(env.LARAVEL_URL, env.SUPABASE_ANON_KEY, opts),
    service: createClient(env.LARAVEL_URL, env.LARAVEL_SERVICE_KEY, opts),
  },
};
const schema = JSON.parse(fs.readFileSync(env.SCHEMA_JSON, 'utf8'));
const tables = Object.keys(schema.tables).filter((t) => !schema.tables[t].internal);

const cases = [];
const add = (name, role, build, o = {}) => cases.push({ name, role, build, ...o });

// --- generic coverage: every table, as service (data/format) and as anon (RLS/grants)
for (const t of tables) {
  const pk = schema.tables[t].pk;
  add(`${t}: service select * order pk limit 200`, 'service', (sb) => {
    let q = sb.from(t).select('*');
    for (const c of pk) q = q.order(c, { ascending: true });
    return q.limit(200);
  });
  add(`${t}: service count`, 'service', (sb) => sb.from(t).select('*', { count: 'exact', head: true }), { countOnly: true });
  add(`${t}: anon select *`, 'anon', (sb) => sb.from(t).select('*').limit(200), { unordered: true });
}

// --- real query shapes taken from the frontend source
add('orders + order_items(*)', 'service', (sb) => sb.from('orders').select('*, order_items(*)').order('created_at', { ascending: false }).limit(20));
add('orders + order_items(cols)', 'service', (sb) => sb.from('orders').select('total, shipping_cost, discount_amount, order_items(quantity, product_price, cost_price, product_id)').order('created_at').limit(30));
add('order_items + nested alias embeds', 'service', (sb) => sb.from('order_items').select('order_id, product_name, quantity, products:product_id(product_images(image_url:url))').order('id').limit(30));
add('products + images', 'anon', (sb) => sb.from('products').select('id, name, name_en, price, product_images(url, is_primary, sort_order)').order('name_en').order('id'));
add('products + variants + color alias', 'service', (sb) => sb.from('products').select('id, name_en, sku, price, cost_price, is_active, product_variants(stock, color:colors(name))').order('name_en').order('id'));
add('customer_reviews + placements alias', 'anon', (sb) => sb.from('customer_reviews').select('*, placements:customer_review_placements(landing_page_id)').order('id'));
add('placements + review !inner', 'anon', (sb) => sb.from('customer_review_placements').select('review:customer_reviews!inner(*)').order('id'));
add('expenses + category', 'service', (sb) => sb.from('expenses').select('*, expense_categories(name_en)').order('id'));
add('site_settings public keys', 'anon', (sb) => sb.from('site_settings').select('key, value').order('key'));
add('site_settings maybeSingle', 'anon', (sb) => sb.from('site_settings').select('value').eq('key', 'site_info').maybeSingle());
add('landing page by slug single', 'anon', (sb) => sb.from('landing_pages').select('*').eq('is_active', true).order('created_at').limit(1).single());
add('orders filters: in + gte + order desc', 'service', (sb) => sb.from('orders').select('id, status, total, created_at').in('status', ['pending', 'confirmed', 'cancelled']).gte('created_at', '2026-01-01T00:00:00+06:00').order('created_at', { ascending: false }));
add('orders or + ilike', 'service', (sb) => sb.from('orders').select('id, customer_name, customer_phone').or('customer_phone.ilike.%017%,customer_name.ilike.%a%').order('id'));
add('orders is null / not', 'service', (sb) => sb.from('orders').select('id, consignment_id').is('consignment_id', null).not('status', 'eq', 'spam').order('id'));
add('orders range + count', 'service', (sb) => sb.from('orders').select('id', { count: 'exact' }).order('created_at', { ascending: false }).range(5, 14));
add('orders count head with filter', 'service', (sb) => sb.from('orders').select('*', { count: 'exact', head: true }).eq('is_deleted', false), { countOnly: true });
add('json path ->>', 'service', (sb) => sb.from('orders').select('id, metadata->>source').order('id').limit(20));
add('tracking_event_logs recent', 'service', (sb) => sb.from('tracking_event_logs').select('*').lt('created_at', env.CUTOFF || '2100-01-01').order('created_at', { ascending: false }).limit(100));
add('bad uuid -> 22P02', 'service', (sb) => sb.from('orders').select('id').eq('id', 'not-a-uuid'));
add('missing table -> PGRST205', 'anon', (sb) => sb.from('reviews').select('*'));
add('missing column -> 42703', 'service', (sb) => sb.from('orders').select('nope'));
add('single on many -> PGRST116', 'service', (sb) => sb.from('orders').select('id').single());

// --- read-only RPCs (never call anything with side effects on the live project)
const svc = clients.supabase.service;
const pick = async (table, cols, f = (q) => q) => (await f(svc.from(table).select(cols)).limit(1).maybeSingle()).data;
const lp = await pick('landing_pages', 'id, slug', (q) => q.eq('is_active', true).eq('status', 'published'));
const vf = await pick('video_funnels', 'slug');
const prod = await pick('products', 'id, slug', (q) => q.eq('is_active', true));
const ord = await pick('orders', 'id, order_number, customer_phone', (q) => q.eq('is_deleted', false).order('created_at', { ascending: true }));
const rpc = (name, role, fn, args = {}, o = {}) => add(`rpc ${fn}${name}`, role, (sb) => sb.rpc(fn, args), o);
rpc('', 'anon', 'get_public_tracking_config');
rpc('', 'anon', 'get_landing_homepage_product');
rpc(' bd', 'anon', 'bd_phone_norm', { p: '+880 1711-000000' });
rpc(' 9digit', 'anon', 'bd_phone_norm', { p: '171100000' });
rpc(' ok', 'anon', 'order_transition_allowed', { _from: 'pending', _to: 'confirmed' });
rpc(' hold', 'anon', 'order_transition_allowed', { _from: 'hold', _to: 'cancelled', _hold_prev: 'waiting' });
rpc(' nullto', 'anon', 'order_transition_allowed', { _from: 'pending', _to: null });
if (lp) {
  rpc('', 'anon', 'get_landing_product_by_landing_slug', { _landing_slug: lp.slug });
  rpc('', 'anon', 'get_landing_page_sections', { _landing_page_id: lp.id });
}
rpc(' missing', 'anon', 'get_landing_product_by_landing_slug', { _landing_slug: 'no-such-page' });
if (prod) {
  rpc('', 'anon', 'get_landing_product_by_slug', { _slug: prod.slug });
  rpc('', 'anon', 'get_landing_product_meta_by_id', { _product_id: prod.id });
}
if (vf) {
  rpc('', 'anon', 'get_public_video_funnel', { _slug: vf.slug });
  rpc('', 'anon', 'get_video_funnel_stats', { _slug: vf.slug, _device_id: 'parity-device-0001' });
  rpc('', 'anon', 'get_video_funnel_comments', { _slug: vf.slug, _limit: 10 });
}
if (ord) {
  rpc('', 'service', 'get_order_for_customer', { _order_number: ord.order_number, _phone: ord.customer_phone });
  rpc('', 'service', 'order_cod_amount', { _order_id: ord.id });
  rpc(' wrong phone', 'service', 'get_order_for_customer', { _order_number: ord.order_number, _phone: '01000000000' });
}
rpc('', 'service', '_write_guard_enabled');
rpc('', 'service', 'get_file_extension', { name: 'Photo.JPG' });
rpc(' anon denied', 'anon', 'change_order_status', { _order_id: '00000000-0000-4000-8000-000000000000', _new_status: 'confirmed' });
rpc(' anon denied svc-only', 'anon', 'get_order_for_customer', { _order_number: '1', _phone: '01711000000' });
rpc(' unknown fn', 'anon', 'definitely_not_a_function');
rpc(' service not staff', 'service', 'get_pathao_settings_safe');

// ------------------------------------------------------------------
const norm = (v) => {
  if (Array.isArray(v)) return v.map(norm);
  if (v && typeof v === 'object') return Object.fromEntries(Object.keys(v).sort().map((k) => [k, norm(v[k])]));
  return v;
};
const firstDiff = (a, b, path = '$') => {
  if (JSON.stringify(a) === JSON.stringify(b)) return null;
  if (typeof a !== typeof b || Array.isArray(a) !== Array.isArray(b) || a === null || b === null || typeof a !== 'object')
    return `${path}: supabase=${JSON.stringify(a)?.slice(0, 200)} laravel=${JSON.stringify(b)?.slice(0, 200)}`;
  if (Array.isArray(a) && a.length !== b.length) return `${path}: length supabase=${a.length} laravel=${b.length}`;
  for (const k of new Set([...Object.keys(a), ...Object.keys(b)])) {
    const d = firstDiff(a[k], b[k], `${path}.${k}`);
    if (d) return d;
  }
  return null;
};
const run = async (c, side) => {
  const r = await c.build(clients[side][c.role]);
  let data = r.data;
  if (c.unordered && Array.isArray(data)) data = [...data].map(norm).sort((x, y) => (JSON.stringify(x) < JSON.stringify(y) ? -1 : 1));
  return { data: c.countOnly ? null : norm(data), error: r.error ? r.error.code ?? r.error.message : null, count: r.count ?? null };
};

const only = env.ONLY ? new RegExp(env.ONLY) : null;
let pass = 0, fail = 0;
const failures = [];
for (const c of cases) {
  if (only && !only.test(c.name)) continue;
  let a, b;
  try { a = await run(c, 'supabase'); } catch (e) { a = { thrown: String(e) }; }
  try { b = await run(c, 'laravel'); } catch (e) { b = { thrown: String(e) }; }
  const d = firstDiff(a, b);
  if (d) { fail++; failures.push(`FAIL ${c.name}\n     ${d}`); } else pass++;
}
console.log(failures.join('\n'));
console.log(`\nparity: ${pass} passed, ${fail} failed, ${pass + fail} total`);
fs.writeFileSync('parity-summary.txt', `${pass} passed, ${fail} failed\n${failures.join('\n')}\n`);
