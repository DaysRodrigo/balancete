#!/usr/bin/env bash
# Smoke test for card #5: queued CSV import with fingerprint idempotency.
# Run from the repo root on the host: bash tests/smoke/05-import.sh
# Uses the dev database, the real redis queue and the fake dataset only.
# It does not wipe anything: it imports under a unique account and, at the end,
# removes only the rows and files it created.

cd "$(dirname "$0")/../.." || exit 1

# The compose worker would take the jobs this script runs by hand: pause it, resume it on exit.
resume_worker() { docker compose start worker >/dev/null 2>&1; }
docker compose stop worker >/dev/null 2>&1
trap resume_worker EXIT

fails=0
account="Smoke Bank $(date +%s)"
csv="evals/dataset/history.csv"

check() {
    local label="$1" got="$2" expected="$3"
    local status="OK"
    if [ "$got" != "$expected" ]; then
        status="FAIL"
        fails=$((fails + 1))
    fi
    printf '[%-4s] %-48s got: %-22s expected: %s\n' "$status" "$label" "$got" "$expected"
}

sql() {
    docker compose exec -T postgres psql -U balancete -d balancete -tAc "$1" 2>/dev/null | tr -d '\r' | sed '/^$/d'
}

import_file() {
    docker compose exec -T app php artisan import:statement "$1" --account="$account" 2>&1 \
        | sed -n 's/.*Import #\([0-9]*\) queued.*/\1/p'
}

# Only the import queue here: the CategorizeBatch jobs it dispatches (queue "llm") would make
# 150 LLM calls. They are drained after the cleanup, when their ids no longer exist (no-ops).
run_worker() {
    docker compose exec -T app php artisan queue:work redis --queue=default --stop-when-empty --tries=1 >/dev/null 2>&1
}

import_row() {
    sql "select status, rows_read, rows_new, rows_duplicated, rows_failed from imports where id = $1" | tr '|' ' '
}

echo "Account used: \"$account\" (dev database, cleaned up at the end)"
echo

# Expected values come straight from the CSV, using integer math on the digits.
expected_rows=$(tail -n +2 "$csv" | grep -c .)
expected_sum=$(tail -n +2 "$csv" | cut -d';' -f3 | tr -d '.,' | awk '{ s += $1 } END { printf "%d", s }')

first=$(import_file "$csv")
check "import 1 accepted (has an id)" "$([ -n "$first" ] && echo yes || echo no)" "yes"
check "import 1 waits in the queue before the worker" "$(sql "select status from imports where id = ${first:-0}")" "pending"

stored="storage/app/private/imports/${first}.csv"
check "file stored under generated name" "$([ -f "$stored" ] && echo "imports/${first}.csv" || echo missing)" "imports/${first}.csv"
check "stored file hash matches imports.file_hash" \
    "$([ "$(sha256sum "$csv" | cut -d' ' -f1)" = "$(sql "select file_hash from imports where id = ${first:-0}")" ] && echo yes || echo no)" "yes"

run_worker
check "import 1 status rows_read new dup failed" "$(import_row "${first:-0}")" "done $expected_rows $expected_rows 0 0"

second=$(import_file "$csv")
run_worker
check "import 2 (same file) rows_read new dup failed" "$(import_row "${second:-0}")" "done $expected_rows 0 $expected_rows 0"

check "transactions for this account" \
    "$(sql "select count(*) from transactions t join imports i on i.id = t.import_id where i.account = '$account'")" "$expected_rows"
check "signed sum of cents equals the CSV" \
    "$(sql "select sum(case when direction = 'in' then amount_cents else -amount_cents end) from transactions t join imports i on i.id = t.import_id where i.account = '$account'")" "$expected_sum"
check "amount_cents column type" \
    "$(sql "select data_type from information_schema.columns where table_name = 'transactions' and column_name = 'amount_cents'")" "bigint"

imports_before=$(sql "select count(*) from imports")
docker compose exec -T app sh -c 'printf "date;description;amount\n01/07/2026;X;-1,00\n" > /tmp/smoke-bad.csv'
bad_exit=$(docker compose exec -T app php artisan import:statement /tmp/smoke-bad.csv --account="$account" >/dev/null 2>&1; echo $?)
docker compose exec -T app rm -f /tmp/smoke-bad.csv
check "invalid CSV rejected (exit code)" "$bad_exit" "1"
check "invalid CSV creates no import" "$(sql "select count(*) from imports")" "$imports_before"

# Cleanup: only what this run created.
ids=$(sql "select id from imports where account = '$account'" | paste -sd,)
if [ -n "$ids" ]; then
    sql "delete from transactions where import_id in ($ids)" >/dev/null
    sql "delete from imports where id in ($ids)" >/dev/null
    for id in ${ids//,/ }; do
        docker compose exec -T app rm -f "storage/app/private/imports/${id}.csv"
    done
fi
docker compose exec -T app php artisan queue:work redis --queue=default,llm --stop-when-empty --tries=1 >/dev/null 2>&1
check "cleanup left no rows for this account" "$(sql "select count(*) from imports where account = '$account'")" "0"

echo
if [ "$fails" -eq 0 ]; then
    echo "All checks passed."
else
    echo "$fails check(s) failed."
    exit 1
fi
