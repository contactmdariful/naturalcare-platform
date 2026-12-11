#!/usr/bin/env python3
"""
Build a single psql script file of \\copy commands, one per table, that
dumps each table from Supabase in Postgres COPY TEXT format into
<export_dir>/<table>.txt.

Why not a bare `select * from table` + `SET timezone='UTC'` in a separate
-c: Supabase's pooled connection (Supavisor, used for IPv4 access from
GitHub runners) may hand different statements in the same psql invocation
to different backend sessions under transaction-mode pooling, so a
session-level SET is not guaranteed to still be in effect by the time the
\\copy runs. Instead every timestamptz column is converted to UTC and
stripped of its zone with `AT TIME ZONE 'UTC'` directly inside each
table's own SELECT list, which is self-contained per statement and needs
no cross-statement session state at all.

Usage:
    build_export_sql.py <manifest.json> <export_dir> <out.sql> [table1,table2,...]

Prints the resolved table list to stdout, one per line (for the caller to
loop over afterwards, e.g. to count exported rows).
"""
import json
import sys


def quote_ident(name: str) -> str:
    return '"' + name.replace('"', '""') + '"'


def select_list(columns: list[dict]) -> str:
    parts = []
    for c in columns:
        name = quote_ident(c["name"])
        if c["pg"] == "timestamptz":
            parts.append(f"({name} AT TIME ZONE 'UTC') AS {name}")
        else:
            parts.append(name)
    return ", ".join(parts)


def users_source(columns: list[dict]) -> str:
    # Hand-mapped from auth.users -> our users migration's column list.
    # Keep in sync with api/database/migrations/0001_01_01_000000_create_users_table.php
    exprs = {
        "id": "id",
        "name": "null::text",
        "email": "email",
        "email_verified_at": "(email_confirmed_at AT TIME ZONE 'UTC')",
        "password": "encrypted_password",
        "remember_token": "null::text",
        "user_metadata": "raw_user_meta_data",
        "app_metadata": "raw_app_meta_data",
        "last_sign_in_at": "(last_sign_in_at AT TIME ZONE 'UTC')",
        "banned_until": "(banned_until AT TIME ZONE 'UTC')",
        "created_at": "(created_at AT TIME ZONE 'UTC')",
        "updated_at": "(updated_at AT TIME ZONE 'UTC')",
    }
    parts = [f"{exprs[c['name']]} AS {quote_ident(c['name'])}" for c in columns]
    return f"(select {', '.join(parts)} from auth.users)"


def main() -> None:
    manifest_path, export_dir, out_sql, *rest = sys.argv[1:]
    manifest = json.load(open(manifest_path))

    wanted = [t.strip() for t in rest[0].split(",") if t.strip()] if rest and rest[0].strip() else list(manifest.keys())
    unknown = [t for t in wanted if t not in manifest]
    if unknown:
        raise SystemExit(f"unknown table(s): {unknown}")

    lines = []
    for t in wanted:
        columns = manifest[t]
        if t == "users":
            source = users_source(columns)
        else:
            source = f"(select {select_list(columns)} from public.{quote_ident(t)})"
        dest = f"{export_dir}/{t}.txt"
        lines.append(f"\\copy {source} to '{dest}' with (format text)")

    # sequences (only public.order_number_seq today) — restored with SETVAL by the importer
    lines.append(f"\\copy (select 'order_number_seq', last_value, is_called from public.order_number_seq) to '{export_dir}/_sequences.txt' with (format text)")

    with open(out_sql, "w") as f:
        f.write("\n".join(lines) + "\n")

    print("\n".join(wanted))


if __name__ == "__main__":
    main()
