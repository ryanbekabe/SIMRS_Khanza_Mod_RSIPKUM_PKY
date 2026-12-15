#!/usr/bin/env python3
"""Create a read-only, visit-scoped JSON snapshot for billing investigation."""

import argparse
import json
import math
import os
import sys
from datetime import date, datetime, time, timedelta, timezone
from decimal import Decimal
from pathlib import Path

import pymysql


VISIT_TABLES = (
    "reg_periksa",
    "nota_inap",
    "billing",
    "detail_nota_inap",
    "detail_piutang_pasien",
    "piutang_pasien",
    "deposit",
    "kamar_inap",
    "temporary_tambahan_potongan",
    "tambahan_biaya",
    "pengurangan_biaya",
    "pengembalian_deposit",
    "tagihan_bpd_jateng",
    "tagihan_bpd_papua",
    "tagihan_bpd_jabar",
    "tagihan_briva",
    "tagihan_mandiri",
    "tagihan_sadewa",
    "tagihan_obat_langsung",
    "rawat_inap_dr",
    "rawat_inap_drpr",
    "rawat_inap_pr",
    "rawat_jl_dr",
    "rawat_jl_drpr",
    "rawat_jl_pr",
    "operasi",
    "periksa_lab",
    "detail_periksa_lab",
    "periksa_radiologi",
    "resep_pulang",
    "detail_pemberian_obat",
    "resep_obat",
)


def json_value(value):
    if isinstance(value, (date, datetime, time)):
        return value.isoformat()
    if isinstance(value, Decimal):
        return str(value)
    if isinstance(value, timedelta):
        return str(value)
    if isinstance(value, bytes):
        return value.hex()
    raise TypeError("Unsupported JSON value: {}".format(type(value).__name__))


def sql_identifier(value):
    return "`{}`".format(value.replace("`", "``"))


def sql_text(value):
    encoded = value.encode("utf-8").hex()
    return "CONVERT(X'{}' USING utf8mb4)".format(encoded)


def sql_value(value):
    if value is None:
        return "NULL"
    if isinstance(value, bool):
        return "1" if value else "0"
    if isinstance(value, Decimal):
        if not value.is_finite():
            raise ValueError("Cannot export a non-finite decimal value.")
        return format(value, "f")
    if isinstance(value, int):
        return str(value)
    if isinstance(value, float):
        if not math.isfinite(value):
            raise ValueError("Cannot export a non-finite floating-point value.")
        return repr(value)
    if isinstance(value, bytes):
        return "X'{}'".format(value.hex())
    if isinstance(value, (date, datetime, time)):
        return sql_text(value.isoformat())
    if isinstance(value, timedelta):
        return sql_text(str(value))
    if isinstance(value, str):
        return sql_text(value)
    raise TypeError("Unsupported SQL value: {}".format(type(value).__name__))


def build_sql_export(snapshot):
    statements = [
        "-- Data-only export generated from a read-only snapshot.",
        "-- INSERT statements only; this file has not been executed.",
        "-- Review before importing: existing primary keys may cause duplicates.",
        "-- Contains sensitive patient and financial data.",
        "",
    ]
    row_count = 0

    for table, entry in snapshot["tables"].items():
        rows = entry.get("rows", [])
        if not rows:
            continue

        columns = list(rows[0].keys())
        table_name = "{}.{}".format(
            sql_identifier(snapshot["schema"]), sql_identifier(table)
        )
        column_names = ", ".join(sql_identifier(column) for column in columns)
        statements.append("-- {}: {} row(s)".format(table, len(rows)))

        for row in rows:
            if list(row.keys()) != columns:
                raise ValueError("Column shape differs within table {}".format(table))
            values = ", ".join(sql_value(row[column]) for column in columns)
            statements.append(
                "INSERT INTO {} ({}) VALUES ({});".format(
                    table_name, column_names, values
                )
            )
            row_count += 1

    return "\n".join(statements) + "\n", row_count


def table_info(cursor, schema, table):
    cursor.execute(
        """
        SELECT COLUMN_NAME
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s
        """,
        (schema, table),
    )
    columns = {row["COLUMN_NAME"] for row in cursor.fetchall()}

    cursor.execute(
        """
        SELECT ENGINE
        FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s
        """,
        (schema, table),
    )
    engine_row = cursor.fetchone()
    return columns, engine_row["ENGINE"] if engine_row else None


def fetch_by_visit(cursor, table, column, visit_number):
    cursor.execute(
        "SELECT * FROM `{}` WHERE `{}` = %s".format(table, column),
        (visit_number,),
    )
    return cursor.fetchall()


def create_snapshot(connection, schema, visit_number):
    snapshot = {
        "created_at_utc": datetime.now(timezone.utc).isoformat(),
        "schema": schema,
        "no_rawat": visit_number,
        "read_only_snapshot": True,
        "tables": {},
        "warnings": [
            "Global staging tables tampjurnal and temporary_bayar_ranap are "
            "excluded because they are not scoped by no_rawat."
        ],
    }

    with connection.cursor() as cursor:
        cursor.execute("START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY")

        for table in VISIT_TABLES:
            columns, engine = table_info(cursor, schema, table)
            if not columns:
                snapshot["tables"][table] = {
                    "status": "not_found",
                    "rows": [],
                }
                continue
            if "no_rawat" not in columns:
                snapshot["tables"][table] = {
                    "status": "skipped_no_no_rawat_column",
                    "rows": [],
                }
                continue

            rows = fetch_by_visit(cursor, table, "no_rawat", visit_number)
            snapshot["tables"][table] = {
                "status": "ok",
                "engine": engine,
                "row_count": len(rows),
                "rows": rows,
            }
            if engine and engine.upper() != "INNODB":
                snapshot["warnings"].append(
                    "{} uses {}; its rows may not share the InnoDB snapshot.".format(
                        table, engine
                    )
                )

        jurnal_columns, jurnal_engine = table_info(cursor, schema, "jurnal")
        detail_columns, detail_engine = table_info(cursor, schema, "detailjurnal")
        jurnal_rows = []
        detail_rows = []

        if {"no_jurnal", "no_bukti"}.issubset(jurnal_columns):
            jurnal_rows = fetch_by_visit(cursor, "jurnal", "no_bukti", visit_number)
            jurnal_ids = [row["no_jurnal"] for row in jurnal_rows]
            if jurnal_ids and "no_jurnal" in detail_columns:
                placeholders = ", ".join(["%s"] * len(jurnal_ids))
                cursor.execute(
                    "SELECT * FROM `detailjurnal` WHERE `no_jurnal` IN ({})".format(
                        placeholders
                    ),
                    jurnal_ids,
                )
                detail_rows = cursor.fetchall()

            snapshot["tables"]["jurnal"] = {
                "status": "ok",
                "engine": jurnal_engine,
                "row_count": len(jurnal_rows),
                "rows": jurnal_rows,
            }
            snapshot["tables"]["detailjurnal"] = {
                "status": "ok",
                "engine": detail_engine,
                "row_count": len(detail_rows),
                "rows": detail_rows,
            }
        else:
            snapshot["tables"]["jurnal"] = {
                "status": "skipped_required_columns_missing",
                "rows": [],
            }
            snapshot["tables"]["detailjurnal"] = {
                "status": "skipped",
                "rows": [],
            }

        connection.rollback()

    return snapshot


def main():
    parser = argparse.ArgumentParser(
        description=(
            "Create read-only JSON and SQL exports of billing-related rows "
            "for one No.Rawat."
        )
    )
    parser.add_argument("no_rawat", help="Visit number, e.g. 2026/12/12/000134")
    parser.add_argument(
        "--out",
        help="Output JSON path (default: billing-backup-<UTC timestamp>.json)",
    )
    parser.add_argument(
        "--sql-out",
        help="Output SQL path (default: same base name as the JSON file)",
    )
    args = parser.parse_args()

    timestamp = datetime.now(timezone.utc).strftime("%Y%m%dT%H%M%SZ")
    json_output = Path(args.out) if args.out else (
        Path.home()
        / "SIMRS-Billing-Backups"
        / "billing-backup-{}.json".format(timestamp)
    )
    sql_output = Path(args.sql_out) if args.sql_out else json_output.with_suffix(".sql")
    if json_output.resolve() == sql_output.resolve():
        parser.error("JSON and SQL output paths must be different.")
    if json_output.exists() or sql_output.exists():
        parser.error("An output file already exists; choose a new output path.")

    required = ("MYSQL_HOST", "MYSQL_USER", "MYSQL_PASSWORD", "MYSQL_DATABASE")
    missing = [key for key in required if not os.environ.get(key)]
    if missing:
        parser.error("Set the required environment variables: " + ", ".join(missing))

    schema = os.environ["MYSQL_DATABASE"]
    connection = pymysql.connect(
        host=os.environ["MYSQL_HOST"],
        port=int(os.environ.get("MYSQL_PORT", "3306")),
        user=os.environ["MYSQL_USER"],
        password=os.environ["MYSQL_PASSWORD"],
        database=schema,
        connect_timeout=10,
        read_timeout=60,
        write_timeout=60,
        autocommit=False,
        cursorclass=pymysql.cursors.DictCursor,
        charset="utf8mb4",
    )

    try:
        snapshot = create_snapshot(connection, schema, args.no_rawat)
    finally:
        connection.close()

    json_payload = json.dumps(
        snapshot, ensure_ascii=False, indent=2, default=json_value
    ) + "\n"
    sql_payload, sql_rows = build_sql_export(snapshot)
    json_output.parent.mkdir(parents=True, exist_ok=True)
    sql_output.parent.mkdir(parents=True, exist_ok=True)
    with json_output.open("x", encoding="utf-8") as file:
        file.write(json_payload)
    with sql_output.open("x", encoding="utf-8", newline="\n") as file:
        file.write(sql_payload)

    total_rows = sum(
        table.get("row_count", 0) for table in snapshot["tables"].values()
    )
    print("Read-only JSON snapshot saved: {}".format(json_output.resolve()))
    print("SQL export saved: {}".format(sql_output.resolve()))
    print("Tables inspected: {}; rows saved: {}".format(
        len(snapshot["tables"]), total_rows
    ))
    print("SQL INSERT statements: {}".format(sql_rows))
    if snapshot["warnings"]:
        print("Warnings:")
        for warning in snapshot["warnings"]:
            print("- {}".format(warning))
    print("Both files contain sensitive patient/financial data; protect access.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
