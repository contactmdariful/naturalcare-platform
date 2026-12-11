#!/usr/bin/env python3
"""
Generates Laravel 12 migration files (Phase 1: create tables, Phase 2: add FKs)
from extracted Postgres/Supabase schema JSON, targeting MySQL/MariaDB 11.4.

Run with: python3 -I generate.py
"""
import json
import os
import re
import collections

SCHEMA_DIR = "/home/claude/schema-extract"
OUT_DIR = "/home/claude/naturalcare-platform/scaffold-migrations"

with open(os.path.join(SCHEMA_DIR, "columns.json")) as f:
    COLUMNS = json.load(f)
with open(os.path.join(SCHEMA_DIR, "constraints.json")) as f:
    CONSTRAINTS = json.load(f)
with open(os.path.join(SCHEMA_DIR, "enums.json")) as f:
    ENUMS = json.load(f)
with open(os.path.join(SCHEMA_DIR, "indexes.json")) as f:
    INDEXES = json.load(f)

# ---------------------------------------------------------------------------
# Organize input data
# ---------------------------------------------------------------------------

TABLES = sorted(set(c["table_name"] for c in COLUMNS))

cols_by_table = collections.defaultdict(list)
for c in COLUMNS:
    cols_by_table[c["table_name"]].append(c)
for t in cols_by_table:
    cols_by_table[t].sort(key=lambda r: r["ordinal_position"])

enum_values = collections.defaultdict(list)
for e in ENUMS:
    enum_values[e["enum_name"]].append((e["enumsortorder"], e["value"]))
for k in enum_values:
    enum_values[k].sort()
    enum_values[k] = [v for _, v in enum_values[k]]
ENUM_NAMES = set(enum_values.keys())

# Group constraints by (table, constraint_name)
cons_groups = collections.defaultdict(list)
for c in CONSTRAINTS:
    cons_groups[(c["table_name"], c["constraint_name"])].append(c)
for k in cons_groups:
    cons_groups[k].sort(key=lambda r: r["ordinal_position"])

pk_groups = {k: v for k, v in cons_groups.items() if v[0]["constraint_type"] == "PRIMARY KEY"}
unique_groups = {k: v for k, v in cons_groups.items() if v[0]["constraint_type"] == "UNIQUE"}
fk_rows = [c for c in CONSTRAINTS if c["constraint_type"] == "FOREIGN KEY"]

pk_by_table = {}
for (t, _name), rows in pk_groups.items():
    pk_by_table[t] = rows

unique_by_table = collections.defaultdict(list)
for (t, name), rows in unique_groups.items():
    unique_by_table[t].append((name, rows))

fk_by_table = collections.defaultdict(list)
for row in fk_rows:
    fk_by_table[row["table_name"]].append(row)

col_lookup = {(c["table_name"], c["column_name"]): c for c in COLUMNS}

# ---------------------------------------------------------------------------
# Notes collector
# ---------------------------------------------------------------------------

notes = {
    "numeric_fallback": [],      # (table, col)
    "unrecognized_type": [],     # (table, col, data_type)
    "json_array_columns": [],    # (table, col)
    "uuid_trait_tables": [],     # table
    "long_text_judgement": [],   # (table, col)
    "shortened_names": [],       # (table, name, original_len)
    "skipped_fk_no_target": [],  # (table, col)
    "skipped_index": [],         # (table, indexname, reason)
    "converted_index": [],       # (table, indexname, note)
    "enum_columns": [],          # (table, col, enum_name, values)
    "dropped_default": [],       # (table, col, original_default, reason)
    "composite_pk_tables": [],   # table
    "natural_key_pk_tables": [], # (table, col)
    "singleton_default_pk": [],  # table
    "timestamps_shorthand_tables": [],  # table
    "indexed_text_to_string": [],  # (table, col, length)
}

# ---------------------------------------------------------------------------
# Helpers
# ---------------------------------------------------------------------------

def studly(snake):
    return "".join(part.capitalize() for part in snake.split("_"))


def php_string(value):
    return "'" + value.replace("\\", "\\\\").replace("'", "\\'") + "'"


def laravel_default_name(table, columns, suffix):
    return "_".join([table] + list(columns) + [suffix])


def short_name(base, maxlen=64):
    """If base exceeds maxlen, shorten deterministically with a hash suffix."""
    if len(base) <= maxlen:
        return base, False
    import hashlib
    h = hashlib.sha1(base.encode()).hexdigest()[:8]
    # keep a readable prefix
    prefix_len = maxlen - len(h) - 1
    shortened = base[:prefix_len] + "_" + h
    return shortened, True


# Columns of Postgres type `text` that participate in a PRIMARY KEY, a UNIQUE
# constraint, a recreated index, or a foreign key relationship to one of the
# above. MySQL/MariaDB (InnoDB) cannot build a key/index on an unbounded
# TEXT/BLOB column without an explicit prefix length, so these columns must be
# mapped to a bounded VARCHAR (Laravel string()) instead of text(), even
# though the generic text-column rule would otherwise pick text(). Lengths
# below are a reasonable judgement call per column's apparent purpose and are
# flagged in NOTES.md for human review.
INDEXED_TEXT_COLUMNS = {
    # natural-key primary keys
    ("checkout_locks", "lock_key"): 255,
    ("fraud_check_cache", "phone"): 20,
    ("order_access_tokens", "token_hash"): 64,
    ("pathao_tokens", "mode"): 20,
    ("permissions", "key"): 150,
    ("tracking_sessions", "session_id"): 64,
    ("tracking_visitors", "visitor_id"): 64,
    # unique constraints
    ("brands", "slug"): 150,
    ("capi_dedupe", "action_source"): 100,
    ("capi_dedupe", "event_name"): 100,
    ("capi_dedupe", "provider"): 50,
    ("categories", "slug"): 150,
    ("coupons", "code"): 50,
    ("courier_provider_settings", "provider"): 50,
    ("couriers", "slug"): 150,
    ("customers", "phone"): 20,
    ("expense_categories", "slug"): 150,
    ("landing_pages", "slug"): 150,
    ("landing_settings", "key"): 150,
    ("orders", "order_number"): 50,
    ("pathao_shipments", "pathao_consignment_id"): 100,
    ("pathao_stores", "mode"): 20,
    ("products", "sku"): 100,
    ("products", "slug"): 150,
    ("role_permissions", "permission_key"): 150,
    ("site_settings", "key"): 150,
    ("sms_dedupe", "event_key"): 100,
    ("spin_funnel_results", "visitor_hash"): 64,
    ("spin_funnels", "slug"): 150,
    ("static_pages", "slug"): 150,
    ("user_permissions", "permission_key"): 150,
    ("video_funnels", "slug"): 150,
    # columns in recreated (non-pk/unique) indexes
    ("abandoned_checkouts", "phone"): 20,
    ("abandoned_checkouts", "status"): 20,
    ("call_click_events", "normalized_phone"): 20,
    ("call_click_events", "session_id"): 64,
    ("customer_devices", "device_id"): 64,
    ("customer_devices", "phone"): 20,
    ("customer_otps", "phone"): 20,
    ("order_lookup_attempts", "client_ip"): 45,
    ("order_lookup_attempts", "token_hash"): 64,
    ("orders", "customer_phone"): 20,
    ("otp_audit_logs", "phone"): 20,
    ("otp_verifications", "token_hash"): 64,
    ("payments", "transaction_id"): 100,
    ("sms_logs", "order_number"): 50,
    ("sms_logs", "phone_number"): 20,
    ("tracking_event_queue", "platform"): 50,
    ("tracking_event_queue", "event_id"): 64,
    ("tracking_sessions", "visitor_id"): 64,  # also FK -> tracking_visitors.visitor_id
    ("tracking_touchpoints", "event_id"): 64,
    ("tracking_touchpoints", "visitor_id"): 64,  # FK -> tracking_visitors.visitor_id
    ("tracking_visitors", "phone"): 20,
    ("video_funnel_comments", "ip_hash"): 64,
    ("video_funnel_reactions", "ip_hash"): 64,
    ("video_funnel_reactions", "kind"): 20,
    ("visitor_attributions", "customer_phone"): 20,
    ("visitor_attributions", "session_id"): 64,
    ("whatsapp_click_events", "normalized_phone"): 20,
    ("whatsapp_click_events", "event_id"): 64,
    # FK child columns referencing a text primary key, not otherwise covered above
    ("tracking_touchpoints", "session_id"): 64,  # FK -> tracking_sessions.session_id
}

LONG_TEXT_COLUMNS = {
    "response", "response_body", "body", "content", "content_bn",
    "description", "description_bn", "description_en",
    "admin_notes", "admin_review_notes", "customer_note", "note", "notes",
    "recovery_notes", "review_text", "about_text", "about_text_en",
    "whatsapp_message", "processing_result", "error", "error_message", "last_error",
}


def literal_default_php(value, laravel_type):
    """Convert a plain (non-function) postgres default literal into a PHP value
    for ->default(...). Returns None if it's not a simple literal we handle."""
    if value is None:
        return None
    v = value.strip()
    if v in ("true", "false"):
        return "true" if v == "true" else "false"
    # numeric literal
    if re.fullmatch(r"-?\d+(\.\d+)?", v):
        return v
    # text literal like 'xxx'::text or 'xxx'::order_status etc.
    m = re.fullmatch(r"'((?:[^'\\]|\\.)*)'(?:::\w+)?", v)
    if m:
        return php_string(m.group(1))
    # jsonb default like '{}'::jsonb or '[]'::jsonb
    m = re.fullmatch(r"'((?:[^'\\]|\\.)*)'::jsonb", v)
    if m:
        return php_string(m.group(1))
    return None


def is_now_default(value):
    if value is None:
        return False
    return value.strip() in ("now()", "CURRENT_TIMESTAMP")


def is_current_date_default(value):
    if value is None:
        return False
    return value.strip() == "CURRENT_DATE"


# ---------------------------------------------------------------------------
# Column -> Blueprint line builder
# ---------------------------------------------------------------------------

def build_column_line(table, col, is_pk_col, pk_is_auto, comment_lines):
    """Returns a list of PHP lines (strings, each already indented with 12 spaces)
    for this one column. comment_lines is a list the function may append
    enum-value comment lines to (for USER-DEFINED columns)."""
    name = col["column_name"]
    dt = col["data_type"]
    udt = col["udt_name"]
    nullable = col["is_nullable"] == "YES"
    default = col["column_default"]
    is_array = col["is_array"]
    lines = []

    def nullable_suffix():
        return "->nullable()" if nullable else ""

    # --- Array columns (is_array True) -> json ---
    if is_array:
        notes["json_array_columns"].append((table, name))
        line = f"$table->json('{name}'){nullable_suffix()}"
        default_php = literal_default_php(default, "json") if default else None
        if default and "::text[]" in default:
            # e.g. '{}'::text[] -> empty json array
            if default.strip() == "'{}'::text[]":
                default_php = php_string("[]")
        if default_php is not None:
            line += f"->default({default_php})"
        lines.append(line + ";")
        return lines

    # --- uuid ---
    if dt == "uuid":
        if default and "gen_random_uuid" not in default:
            notes["dropped_default"].append((table, name, default, "Postgres/Supabase-specific default (not a literal, and not gen_random_uuid()); MySQL has no equivalent function - column left without a DB default, must be set by the application"))
        if is_pk_col and pk_is_auto:
            lines.append(f"$table->uuid('{name}')->primary();")
        else:
            line = f"$table->uuid('{name}'){nullable_suffix()}"
            if is_pk_col:
                line += "->primary()"
            lines.append(line + ";")
        return lines

    # --- integer primary key with nextval -> id()/bigIncrements() ---
    if is_pk_col and pk_is_auto and dt in ("integer", "bigint"):
        if name == "id":
            lines.append(f"$table->id('{name}');")
        else:
            lines.append(f"$table->bigIncrements('{name}');")
        return lines

    # --- integer / bigint / smallint (non auto-increment, possibly PK) ---
    if dt in ("integer", "bigint", "smallint"):
        method = {"integer": "integer", "bigint": "bigInteger", "smallint": "smallInteger"}[dt]
        line = f"$table->{method}('{name}'){nullable_suffix()}"
        default_php = literal_default_php(default, method)
        if default_php is not None:
            line += f"->default({default_php})"
        if is_pk_col:
            line += "->primary()"
        lines.append(line + ";")
        return lines

    # --- boolean ---
    if dt == "boolean":
        line = f"$table->boolean('{name}'){nullable_suffix()}"
        if default is not None and default.strip() in ("true", "false"):
            line += f"->default({default.strip()})"
        lines.append(line + ";")
        return lines

    # --- jsonb/json ---
    if dt in ("jsonb", "json"):
        notes["json_array_columns"].append((table, name + " (object/jsonb, not array)"))
        line = f"$table->json('{name}'){nullable_suffix()}"
        default_php = literal_default_php(default, "json")
        if default_php is not None:
            line += f"->default({default_php})"
        lines.append(line + ";")
        return lines

    # --- numeric/decimal ---
    if dt == "numeric":
        prec = col["numeric_precision"]
        scale = col["numeric_scale"]
        if prec is None or scale is None:
            notes["numeric_fallback"].append((table, name))
            prec, scale = 20, 6
        line = f"$table->decimal('{name}', {prec}, {scale}){nullable_suffix()}"
        default_php = literal_default_php(default, "decimal")
        if default_php is not None:
            line += f"->default({default_php})"
        if is_pk_col:
            line += "->primary()"
        lines.append(line + ";")
        return lines

    # --- date ---
    if dt == "date":
        line = f"$table->date('{name}'){nullable_suffix()}"
        if is_current_date_default(default):
            line += "->useCurrent()"
        lines.append(line + ";")
        return lines

    # --- timestamp with/without time zone ---
    if dt in ("timestamp with time zone", "timestamp without time zone"):
        line = f"$table->timestamp('{name}', 6){nullable_suffix()}"
        if is_now_default(default):
            line += "->useCurrent()"
        elif default is not None:
            notes["dropped_default"].append((table, name, default, "non-translatable timestamp default expression; left without a DB default"))
        lines.append(line + ";")
        return lines

    # --- inet ---
    if udt == "inet":
        line = f"$table->string('{name}', 45){nullable_suffix()}"
        if is_pk_col:
            line += "->primary()"
        lines.append(line + ";")
        return lines

    # --- USER-DEFINED (enum) ---
    if dt == "USER-DEFINED" and udt in ENUM_NAMES:
        values = enum_values[udt]
        notes["enum_columns"].append((table, name, udt, values))
        comment_lines.append(f"            // {name}: allowed values ({udt} enum) - " + ", ".join(values))
        line = f"$table->string('{name}', 50){nullable_suffix()}"
        default_php = literal_default_php(default, "string")
        if default_php is not None:
            line += f"->default({default_php})"
        lines.append(line + ";")
        return lines

    # --- text (incl. character varying with no maxlen recorded) ---
    if dt in ("text", "character varying"):
        maxlen = col["character_maximum_length"]
        forced_len = INDEXED_TEXT_COLUMNS.get((table, name))
        if forced_len is not None:
            notes["indexed_text_to_string"].append((table, name, forced_len))
            line = f"$table->string('{name}', {forced_len}){nullable_suffix()}"
            default_php = literal_default_php(default, "string")
            if default_php is not None:
                line += f"->default({default_php})"
            if is_pk_col:
                line += "->primary()"
            lines.append(line + ";")
            return lines
        if maxlen is not None and maxlen <= 255:
            line = f"$table->string('{name}', {maxlen}){nullable_suffix()}"
        else:
            use_long = name in LONG_TEXT_COLUMNS
            if use_long:
                notes["long_text_judgement"].append((table, name))
                line = f"$table->longText('{name}'){nullable_suffix()}"
            else:
                line = f"$table->text('{name}'){nullable_suffix()}"
        default_php = literal_default_php(default, "text")
        if default_php is not None:
            line += f"->default({default_php})"
        if is_pk_col:
            line += "->primary()"
        lines.append(line + ";")
        return lines

    # --- fallback: unrecognized type ---
    notes["unrecognized_type"].append((table, name, dt))
    line = f"$table->text('{name}'){nullable_suffix()} /* FIXME: unrecognized pg data_type \"{dt}\" (udt_name \"{udt}\") - verify mapping */"
    lines.append(line + ";")
    return lines


# ---------------------------------------------------------------------------
# Extra index handling (hand-classified; see analysis notes)
# ---------------------------------------------------------------------------
# Each entry: table -> list of (kind, columns, name_hint)
# kind: 'index' (plain, non-unique), 'unique' (plain unique, no partial condition)
# Skipped entries are only added to notes.

def strip_order(col_expr):
    return re.sub(r"\s+(DESC|ASC)$", "", col_expr.strip(), flags=re.IGNORECASE)


EXTRA_INDEX_PLAN = {
    ("abandoned_checkouts", "idx_abandoned_phone_status"): ("index", ["phone", "status"]),
    ("blocked_entries", "blocked_entries_type_value_key"): ("unique", ["type", "value"]),
    ("call_click_events", "idx_call_click_events_phone_time"): ("index", ["normalized_phone", "clicked_at"]),
    ("call_click_events", "idx_call_click_events_session"): ("index", ["session_id"]),
    ("customer_devices", "customer_devices_device_idx"): ("index", ["device_id"]),
    ("customer_devices", "customer_devices_device_phone_key"): ("unique", ["device_id", "phone"]),
    ("customer_devices", "customer_devices_phone_idx"): ("index", ["phone"]),
    ("customer_otps", "idx_customer_otps_created_at"): ("index", ["created_at"]),
    ("customer_otps", "idx_customer_otps_phone_unverified"): ("index", ["phone"]),  # was partial WHERE verified_at IS NULL
    ("customer_review_placements", "idx_customer_review_placements_lp"): ("index", ["landing_page_id"]),
    ("customer_reviews", "idx_customer_reviews_order"): ("index", ["display_order", "created_at"]),
    ("customers", "idx_customers_is_deleted"): ("index", ["is_deleted"]),
    ("incomplete_checkout_audit", "incomplete_checkout_audit_checkout_id_created_at_idx"): ("index", ["checkout_id", "created_at"]),
    ("order_attempts", "order_attempts_device_created_idx"): ("index", ["device_id", "created_at"]),
    ("order_attempts", "order_attempts_phone_created_idx"): ("index", ["phone", "created_at"]),
    ("order_audit_history", "order_audit_history_order_idx"): ("index", ["order_id", "created_at"]),
    ("order_lookup_attempts", "order_lookup_attempts_ip_idx"): ("index", ["client_ip", "created_at"]),
    ("order_lookup_attempts", "order_lookup_attempts_token_idx"): ("index", ["token_hash", "created_at"]),
    ("order_notes", "idx_order_notes_order"): ("index", ["order_id", "created_at"]),
    ("orders", "orders_device_id_created_at_idx"): ("index", ["device_id", "created_at"]),
    ("orders", "orders_idempotency_key_uniq"): ("skip", "expression index on metadata->>'idempotency_key' (JSON functional unique index) - not portable; enforce idempotency at the application layer, or add a MySQL generated column + unique index on it if needed"),
    ("orders", "orders_phone_created_at_idx"): ("index", ["customer_phone", "created_at"]),
    ("otp_audit_logs", "idx_otp_audit_created_at"): ("index", ["created_at"]),
    ("otp_audit_logs", "idx_otp_audit_phone"): ("index", ["phone"]),
    ("otp_verifications", "otp_verifications_token_hash_idx"): ("index", ["token_hash"]),
    ("pathao_areas", "pathao_areas_pathao_area_id_key"): ("unique", ["pathao_area_id"]),
    ("pathao_cities", "pathao_cities_pathao_city_id_key"): ("unique", ["pathao_city_id"]),
    ("pathao_webhook_logs", "idx_pathao_webhook_logs_created_at"): ("index", ["created_at"]),
    ("pathao_zones", "pathao_zones_pathao_zone_id_key"): ("unique", ["pathao_zone_id"]),
    ("payments", "payments_order_id_idx"): ("index", ["order_id"]),
    ("payments", "payments_transaction_id_key"): ("unique", ["transaction_id"]),  # partial WHERE NOT NULL -> MySQL unique already allows multiple NULLs
    ("sms_logs", "idx_sms_logs_created_at"): ("index", ["created_at"]),
    ("sms_logs", "idx_sms_logs_order_number"): ("index", ["order_number"]),
    ("sms_logs", "idx_sms_logs_phone_number"): ("index", ["phone_number"]),
    ("spin_funnel_results", "spin_results_product_idx"): ("index", ["product_id"]),
    ("spin_funnels", "spin_funnels_product_idx"): ("index", ["product_id"]),
    ("tracking_alerts", "idx_tracking_alerts_resolved"): ("index", ["is_resolved"]),  # was partial WHERE is_resolved = false
    ("tracking_event_logs", "idx_tracking_logs_event_id"): ("index", ["event_id"]),
    ("tracking_event_logs", "idx_tracking_logs_order_id"): ("index", ["order_id"]),
    ("tracking_event_queue", "idx_tracking_event_queue_due"): ("index", ["status", "next_retry_at"]),
    ("tracking_event_queue", "idx_tracking_queue_status_retry"): ("skip", "duplicate of idx_tracking_event_queue_due (same columns), was a partial index WHERE status='pending' - not recreated to avoid a redundant index"),
    ("tracking_event_queue", "uq_tracking_event_queue_platform_event"): ("unique", ["platform", "event_id"]),
    ("tracking_sessions", "idx_tracking_sessions_visitor"): ("index", ["visitor_id", "started_at"]),
    ("tracking_touchpoints", "idx_tracking_touchpoints_event_id"): ("unique", ["event_id"]),  # partial WHERE NOT NULL -> MySQL unique already allows multiple NULLs
    ("tracking_touchpoints", "idx_tracking_touchpoints_visitor"): ("index", ["visitor_id", "occurred_at"]),
    ("tracking_visitors", "idx_tracking_visitors_phone"): ("index", ["phone"]),
    ("video_funnel_comments", "video_funnel_comments_funnel_status_idx"): ("index", ["funnel_id", "status", "created_at"]),
    ("video_funnel_comments", "video_funnel_comments_ip_idx"): ("index", ["ip_hash", "created_at"]),
    ("video_funnel_reactions", "video_funnel_reactions_funnel_kind_idx"): ("index", ["funnel_id", "kind"]),
    ("video_funnel_reactions", "video_funnel_reactions_ip_idx"): ("index", ["ip_hash", "kind", "created_at"]),
    ("video_funnel_reactions", "video_funnel_reactions_one_like"): ("skip", "partial unique index (funnel_id, device_id) WHERE kind='like' - MySQL has no partial/filtered indexes; enforce 'one like per device per funnel' in the application layer (e.g. check-then-insert in a transaction, or a separate likes-only table with a true unique constraint)"),
    ("video_funnel_reviews", "video_funnel_reviews_active_order_idx"): ("index", ["is_active", "display_order", "created_at"]),
    ("video_funnels", "video_funnels_product_idx"): ("index", ["product_id"]),
    ("visitor_attributions", "visitor_attributions_call_idx"): ("index", ["call_clicked_at"]),  # was partial WHERE call_clicked = true
    ("visitor_attributions", "visitor_attributions_phone_seen_idx"): ("index", ["customer_phone", "last_seen_at"]),
    ("visitor_attributions", "visitor_attributions_session_id_uidx"): ("unique", ["session_id"]),
    ("visitor_attributions", "visitor_attributions_wa_idx"): ("index", ["whatsapp_clicked_at"]),  # was partial WHERE whatsapp_clicked = true
    ("webhook_logs", "idx_webhook_logs_created_at"): ("index", ["created_at"]),
    ("webhook_logs", "idx_webhook_logs_order_id"): ("index", ["order_id"]),
    ("whatsapp_click_events", "idx_wa_click_events_phone_time"): ("index", ["normalized_phone", "clicked_at"]),
    ("whatsapp_click_events", "whatsapp_click_events_event_id_uidx"): ("unique", ["event_id"]),
}

PARTIAL_INDEX_NOTES = {
    ("customer_otps", "idx_customer_otps_phone_unverified"): "originally a partial index on (phone) WHERE verified_at IS NULL; recreated as a full index on (phone) since MySQL/MariaDB has no partial/filtered indexes",
    ("payments", "payments_transaction_id_key"): "originally a partial unique index on (transaction_id) WHERE transaction_id IS NOT NULL; recreated as a plain unique index - safe because MySQL/MariaDB unique indexes already permit multiple NULLs, matching the Postgres partial-unique intent",
    ("tracking_alerts", "idx_tracking_alerts_resolved"): "originally a partial index on (is_resolved) WHERE is_resolved = false; recreated as a full index on (is_resolved) since MySQL/MariaDB has no partial/filtered indexes",
    ("tracking_touchpoints", "idx_tracking_touchpoints_event_id"): "originally a partial unique index on (event_id) WHERE event_id IS NOT NULL; recreated as a plain unique index - safe because MySQL/MariaDB unique indexes already permit multiple NULLs",
    ("visitor_attributions", "visitor_attributions_call_idx"): "originally a partial index on (call_clicked_at) WHERE call_clicked = true; recreated as a full index since MySQL/MariaDB has no partial/filtered indexes",
    ("visitor_attributions", "visitor_attributions_wa_idx"): "originally a partial index on (whatsapp_clicked_at) WHERE whatsapp_clicked = true; recreated as a full index since MySQL/MariaDB has no partial/filtered indexes",
}

# Verify every "extra" index found in indexes.json (non-pkey) is accounted for
def verify_extra_index_coverage():
    covered = collections.defaultdict(set)
    for (t, name), rows in list(pk_groups.items()) + list(unique_groups.items()):
        colstuple = tuple(x["column_name"] for x in rows)
        covered[t].add(colstuple)
    missing = []
    for i in INDEXES:
        if i["indexname"].endswith("_pkey"):
            continue
        d = i["indexdef"]
        m = re.search(r"USING (\w+)", d)
        method = m.group(1) if m else None
        if method and method != "btree":
            continue
        m2 = re.search(r"\(([^)]+)\)$", d)
        colstr = m2.group(1) if m2 else ""
        colslist = tuple(strip_order(c) for c in colstr.split(","))
        t = i["tablename"]
        if colslist in covered[t]:
            continue
        key = (t, i["indexname"])
        if key not in EXTRA_INDEX_PLAN:
            missing.append(key)
    return missing


missing = verify_extra_index_coverage()
if missing:
    raise SystemExit(f"Unhandled extra indexes found, update EXTRA_INDEX_PLAN: {missing}")

# Record skip/partial notes now
for (t, iname), plan in EXTRA_INDEX_PLAN.items():
    if plan[0] == "skip":
        notes["skipped_index"].append((t, iname, plan[1]))
    if (t, iname) in PARTIAL_INDEX_NOTES:
        notes["converted_index"].append((t, iname, PARTIAL_INDEX_NOTES[(t, iname)]))

print("All extra indexes accounted for:", len(EXTRA_INDEX_PLAN))

# ---------------------------------------------------------------------------
# Phase 1: per-table CREATE TABLE migrations
# ---------------------------------------------------------------------------

def table_pk_info(table):
    """Return (pk_columns_list, is_single_auto) where is_single_auto means a
    single PK column that is DB-generated (uuid gen_random_uuid or
    int nextval) and should use ->primary()-as-part-of-column-def / id()."""
    rows = pk_by_table.get(table)
    if not rows:
        return [], False
    pk_cols = [r["column_name"] for r in rows]
    if len(pk_cols) > 1:
        notes["composite_pk_tables"].append(table)
        return pk_cols, False
    col = col_lookup[(table, pk_cols[0])]
    default = col["column_default"] or ""
    if col["data_type"] == "uuid" and "gen_random_uuid" in default:
        notes["uuid_trait_tables"].append(table)
        return pk_cols, True
    if col["data_type"] in ("integer", "bigint") and "nextval" in default:
        return pk_cols, True
    # natural / non-auto-generated key
    if col["data_type"] == "integer" and default.strip() == "1":
        notes["singleton_default_pk"].append(table)
    else:
        notes["natural_key_pk_tables"].append((table, pk_cols[0]))
    return pk_cols, False


def generate_table_migration(table, index_num):
    cols = cols_by_table[table]
    pk_cols, pk_is_auto = table_pk_info(table)
    comment_lines = []
    body_lines = []

    # created_at/updated_at shorthand detection
    names = {c["column_name"]: c for c in cols}
    use_timestamps_shorthand = False
    if "created_at" in names and "updated_at" in names:
        ca, ua = names["created_at"], names["updated_at"]
        if (ca["data_type"] == "timestamp with time zone" and ua["data_type"] == "timestamp with time zone"
                and ca["is_nullable"] == "YES" and ua["is_nullable"] == "YES"):
            use_timestamps_shorthand = True
            notes["timestamps_shorthand_tables"].append(table)

    for col in cols:
        name = col["column_name"]
        if use_timestamps_shorthand and name in ("created_at", "updated_at"):
            continue
        is_pk_col = name in pk_cols and len(pk_cols) == 1
        lines = build_column_line(table, col, is_pk_col, pk_is_auto, comment_lines)
        body_lines.extend(lines)

    if use_timestamps_shorthand:
        body_lines.append("$table->timestamps(6);")

    # composite primary key
    if len(pk_cols) > 1:
        cols_php = ", ".join(php_string(c) for c in pk_cols)
        body_lines.append(f"$table->primary([{cols_php}]);")

    # unique constraints
    for name, rows in unique_by_table.get(table, []):
        ucols = [r["column_name"] for r in rows]
        default_name = laravel_default_name(table, ucols, "unique")
        final_name, shortened = short_name(default_name)
        if shortened:
            notes["shortened_names"].append((table, default_name, final_name))
        cols_php = ", ".join(php_string(c) for c in ucols)
        if shortened:
            body_lines.append(f"$table->unique([{cols_php}], {php_string(final_name)});")
        else:
            body_lines.append(f"$table->unique([{cols_php}]);")

    # extra indexes
    for (t, iname), plan in EXTRA_INDEX_PLAN.items():
        if t != table:
            continue
        kind = plan[0]
        if kind == "skip":
            continue
        icols = plan[1]
        default_name = laravel_default_name(table, icols, "index" if kind == "index" else "unique")
        final_name, shortened = short_name(default_name)
        if shortened:
            notes["shortened_names"].append((table, default_name, final_name))
        cols_php = ", ".join(php_string(c) for c in icols)
        method = "index" if kind == "index" else "unique"
        if shortened:
            body_lines.append(f"$table->{method}([{cols_php}], {php_string(final_name)});")
        else:
            body_lines.append(f"$table->{method}([{cols_php}]);")

    class_name = "Create" + studly(table) + "Table"
    timestamp = f"2024_01_01_{index_num:06d}"
    filename = f"{timestamp}_create_{table}_table.php"

    indent_body = "\n".join("            " + l for l in body_lines)
    comment_block = ""
    if comment_lines:
        comment_block = "\n".join(comment_lines) + "\n"

    php = f"""<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{{
    /**
     * Run the migrations.
     */
    public function up(): void
    {{
        Schema::create('{table}', function (Blueprint $table) {{
{comment_block}{indent_body}
        }});
    }}

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {{
        Schema::dropIfExists('{table}');
    }}
}};
"""
    return filename, php


# ---------------------------------------------------------------------------
# Phase 2: Add foreign keys
# ---------------------------------------------------------------------------

DELETE_RULE_MAP = {
    "CASCADE": "cascadeOnDelete()",
    "SET NULL": "nullOnDelete()",
    "RESTRICT": "restrictOnDelete()",
    "NO ACTION": "restrictOnDelete()",
}


def generate_phase2_migration():
    sections = []
    for table in TABLES:
        rows = fk_by_table.get(table)
        if not rows:
            continue
        table_lines = []
        for fk in rows:
            col = fk["column_name"]
            ftable = fk["foreign_table"]
            fcol = fk["foreign_column"]
            if not ftable:
                notes["skipped_fk_no_target"].append((table, col))
                continue
            default_name = f"{table}_{col}_foreign"
            final_name, shortened = short_name(default_name, 64)
            if shortened:
                notes["shortened_names"].append((table, default_name, final_name))
            delete_method = DELETE_RULE_MAP.get(fk["delete_rule"], "restrictOnDelete()")
            line = (f"$table->foreign('{col}'"
                    + (f", '{final_name}'" if shortened else "")
                    + f")->references('{fcol}')->on('{ftable}')->{delete_method};")
            table_lines.append(line)
        if not table_lines:
            continue
        indent_body = "\n".join("            " + l for l in table_lines)
        sections.append(f"""        Schema::table('{table}', function (Blueprint $table) {{
{indent_body}
        }});""")

    down_sections = []
    for table in TABLES:
        rows = fk_by_table.get(table)
        if not rows:
            continue
        drop_lines = []
        for fk in rows:
            col = fk["column_name"]
            ftable = fk["foreign_table"]
            if not ftable:
                continue
            default_name = f"{table}_{col}_foreign"
            final_name, shortened = short_name(default_name, 64)
            if shortened:
                drop_lines.append(f"$table->dropForeign('{final_name}');")
            else:
                drop_lines.append(f"$table->dropForeign(['{col}']);")
        if not drop_lines:
            continue
        indent_body = "\n".join("            " + l for l in drop_lines)
        down_sections.append(f"""        Schema::table('{table}', function (Blueprint $table) {{
{indent_body}
        }});""")

    up_body = "\n\n".join(sections)
    down_body = "\n\n".join(down_sections)

    php = f"""<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{{
    /**
     * Run the migrations.
     */
    public function up(): void
    {{
{up_body}
    }}

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {{
{down_body}
    }}
}};
"""
    return "2024_01_02_000000_add_foreign_keys.php", php


# ---------------------------------------------------------------------------
# Write files + php -l validation
# ---------------------------------------------------------------------------

import subprocess

written_files = []
lint_failures = []

for idx, table in enumerate(TABLES, start=1):
    filename, php = generate_table_migration(table, idx)
    path = os.path.join(OUT_DIR, filename)
    with open(path, "w") as f:
        f.write(php)
    written_files.append(path)

filename, php = generate_phase2_migration()
path = os.path.join(OUT_DIR, filename)
with open(path, "w") as f:
    f.write(php)
written_files.append(path)

for path in written_files:
    result = subprocess.run(["php", "-l", path], capture_output=True, text=True)
    if result.returncode != 0:
        lint_failures.append((path, result.stdout + result.stderr))

print(f"Wrote {len(written_files)} migration files.")
if lint_failures:
    print(f"LINT FAILURES: {len(lint_failures)}")
    for p, out in lint_failures:
        print("----", p)
        print(out)
else:
    print("All files passed php -l")

# Save notes dict for the NOTES.md writer step
import pickle
with open(os.path.join(OUT_DIR, "_notes.pkl"), "wb") as f:
    pickle.dump(notes, f)
