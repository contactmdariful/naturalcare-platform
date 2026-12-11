# Pre-existing issues found while porting (already broken on Supabase today)

Ported *as-is* so nothing changes silently at cutover. Each can be fixed later as a normal change.

| Where | What happens today on Supabase | Why |
|---|---|---|
| RPC `analytics_district_rollup` | Always fails: `column "total_amount" does not exist` | The function sums `orders.total_amount`; the column is `total`. |
| RPC `tracking_provider_integrity` | Always fails: `column "recovered_attribution" does not exist` | References `orders.recovered_attribution`, which was never created. |
| Frontend tables `reviews`, `tracking_event_mappings`, `security_alerts`, `messenger_leads` | Every query errors (PGRST205, table not found) | Tables don't exist in the database. |
| Frontend RPCs `permanent_delete_abandoned`, `get_coupon_by_code`, `analytics_attribution_sources`, `analytics_attribution_health` | Every call errors (PGRST202, function not found) | Functions were removed from the database but are still called. |
| Scheduled jobs (`cron.schedule` in migrations) | Never run | `pg_cron` / `pg_net` extensions are not installed on the project. |

## Found while porting the 39 edge functions (fixed in the Laravel port, intent was clear)

| Original | What happened on Supabase | Port |
|---|---|---|
| RPC `has_permission` | Always errored (referenced columns that don't exist) → `lookup-attribution` always 403 | Implemented on the real columns (`user_permissions.override_type`, `role_permissions.permission_key`); key is `manage_orders`. |
| RPC `try_lock_order` | Always errored (wrote `activity_logs.order_id/message`, which don't exist) → `attribution-recovery` always `lock_unavailable` | Uses `entity_type/entity_id/details`. |
| `attribution-quality-scan` | Used `tracking_alerts.resolved` | Uses `is_resolved`. |
| `low-stock-notification` | `sms_logs` insert without the NOT NULL `phone` | Phone included. |
| `meta-purchase-confirm` | Read `abandoned_checkouts.metadata` (missing) | Uses `attribution`. |
| `orders.recovered_attribution` etc. | Columns missing | Added (migration 000006). |

## Features whose tables never existed (still non-functional, same as today)

`announcement_bar, coupon_usage, customer_auth_tokens, customer_courier_ratings, ga4_cache, ga4_status_events, homepage_sections, landing_campaign_map, menu_items, menus, messenger_leads, newsletter_subscribers, order_limit_notifications, product_packaging_variants, product_sizes, security_alerts, sizes, stock_adjustments, theme_settings, tracking_cron_logs, tracking_event_mappings`, and the attribution/low-stock tables. Edge functions that depend on them error or no-op exactly like the originals. Say the word and they can be created properly.

## Behaviour changes at cutover (unavoidable)

- Everyone (admins, customers) must log in again once: session tokens were signed by Supabase.
- Realtime is delivered by 3-second polling (`/api/realtime/v1/poll`), not websockets; DELETE events are not pushed.
- Storage objects live on the server disk (`storage/app/objects`, outside the web root); stored URLs are rewritten to `/api/storage/v1/object/public/...`. The 6 buckets are served anonymously (they already were, via 10-year signed URLs); uploads/lists/deletes are staff-only.
- No scheduled jobs: Supabase logs show only browser traffic to the functions (no external cron callers), and `pg_cron` was never installed.
