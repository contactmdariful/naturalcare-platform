# Pre-existing issues found while porting (already broken on Supabase today)

Ported *as-is* so nothing changes silently at cutover. Each can be fixed later as a normal change.

| Where | What happens today on Supabase | Why |
|---|---|---|
| RPC `analytics_district_rollup` | Always fails: `column "total_amount" does not exist` | The function sums `orders.total_amount`; the column is `total`. |
| RPC `tracking_provider_integrity` | Always fails: `column "recovered_attribution" does not exist` | References `orders.recovered_attribution`, which was never created. |
| Frontend tables `reviews`, `tracking_event_mappings`, `security_alerts`, `messenger_leads` | Every query errors (PGRST205, table not found) | Tables don't exist in the database. |
| Frontend RPCs `permanent_delete_abandoned`, `get_coupon_by_code`, `analytics_attribution_sources`, `analytics_attribution_health` | Every call errors (PGRST202, function not found) | Functions were removed from the database but are still called. |
| Scheduled jobs (`cron.schedule` in migrations) | Never run | `pg_cron` / `pg_net` extensions are not installed on the project. |
