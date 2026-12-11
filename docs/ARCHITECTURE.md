# Natural Care — backend migration architecture

## সংক্ষেপে (Bengali summary)
Frontend (React/Vite) এর কোড প্রায় একটুও বদলাবে না। Frontend এখন `@supabase/supabase-js`
লাইব্রেরি দিয়ে Supabase-এর HTTP API-তে কথা বলে। আমরা Laravel-এ **হুবহু সেই একই HTTP API**
(PostgREST `/rest/v1`, Auth `/auth/v1`, Edge Functions `/functions/v1`) বানাচ্ছি, যেটা
MySQL থেকে ডেটা দেয়। তারপর frontend-এ শুধু backend URL টা বদলে দিলেই (৩টা ফাইলে ১ লাইন করে)
পুরো সাইট Laravel + MySQL-এ চলবে — UI, ফিচার, বাটন সব আগের মতো।

## Why a wire-compatible backend instead of rewriting the frontend
Inventory of the live frontend (`naturelcareltd-com@lovable-sync 87e5a66`):

| Surface | Usage |
|---|---|
| `supabase.from(table)` query builder | ~470 call sites in 184 files, 72 tables |
| `supabase.rpc(fn)` | 46 functions, 60 call sites |
| Edge functions (`functions.invoke` / `fetch .../functions/v1/x`) | 32 functions |
| `supabase.auth.*` | signInWithPassword, getSession/getUser, refreshSession, signOut, updateUser, resetPasswordForEmail |
| Realtime channels | 16 call sites |
| Hard-coded backend URL | 3 files (`integrations/supabase/client.ts`, `lib/backendConfig.ts`, `lib/abandonedCheckoutDraft.ts`) |

Rewriting 470 query sites by hand is where UI/behaviour regressions would come from.
Speaking the same protocol keeps every one of them untouched, and makes the
port *testable*: the same HTTP request can be sent to Supabase and to Laravel and
the JSON responses diffed (parity tests).

## Layout (`api/app/Supa`)
- `Schema` — table/column/type/default/PK/FK map (`database/supabase/schema.json`, generated from the live Supabase catalog).
- `AuthContext`, `Jwt` — role (`anon` / `authenticated` / `service_role`) + `auth.uid()` from the Bearer JWT.
- `Policies` — port of the 166 RLS policies (same predicates: `is_staff`, `can_edit_orders`, `is_admin`, `has_role`, owner checks, public-read rules).
- `Query/*` — PostgREST request parser (select tree with embeds/aliases/`!inner`, filters incl. `or=()`/`not.`, order, limit/offset/Range, count, single-object) and MySQL executor.
- `Casts` — MySQL → PostgREST JSON fidelity (booleans, numeric as numbers, json parsed, `timestamptz` as `YYYY-MM-DDTHH:MM:SS.ffffff+00:00`) and JSON → MySQL.
- `Writer` — insert/upsert/update/delete with Postgres defaults (`now()`, `gen_random_uuid()`, literals), triggers, policy checks, `RETURNING`.
- `Triggers/*` — ports of the 35 live Postgres triggers; fired by `Writer`, so REST writes and RPC ports behave the same.
- `Rpc/*` — ports of the Postgres functions called via `/rest/v1/rpc/*`.
- `Functions/*` — ports of the Deno edge functions.

## Source of truth for porting
Live database catalog, not the migrations folder: 93 of the 116 live function
bodies match the latest migration text byte-for-byte (md5 of `prosrc`); the other
23 were changed outside migrations and are ported from `pg_get_functiondef` of
the live DB.

## Known gaps to close before cutover
- Realtime (websocket) — check each of the 16 channel usages; replace with polling where the UI depends on it.
- Storage — product images etc. are public URLs on Supabase Storage; keep working while Supabase stays up (30 days), then copy files to cPanel and rewrite URLs.
- Frontend references to 4 tables that don't exist even in Supabase (`reviews`, `tracking_event_mappings`, `security_alerts`, `messenger_leads`) — those calls already fail today; the new backend returns the same PostgREST "table not found" error.
