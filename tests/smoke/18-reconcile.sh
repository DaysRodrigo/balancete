#!/usr/bin/env bash
# Smoke test for card #18: bills + deterministic reconciliation at the end of a real import.
# Run from the repo root on the host: bash tests/smoke/18-reconcile.sh
# Needs the stack up and the migrations run. Uses the dev database, the real redis queue
# (import queue only) and fake data only. No Ollama: the CategorizeBatch jobs the import
# dispatches (queue "llm") are drained after the cleanup, when their ids no longer exist.
# Dates are in 2031 so nothing else in the dev database falls within 3 days of the bills.
# Note: like the app, the import reconciles ANY open bill of the dev database that matches.
# It removes only what it created (trap), so running it twice is harmless.

cd "$(dirname "$0")/../.." || exit 1

# The compose worker would take the jobs this script runs by hand: pause it, resume it on exit.
resume_worker() { docker compose start worker >/dev/null 2>&1; }
docker compose stop worker >/dev/null 2>&1
trap resume_worker EXIT

fails=0
run_id=$(date +%s)
account="Smoke Bank 18 $run_id"
unique="FORNECEDOR SMOKE UNICO $run_id"
twice="FORNECEDOR SMOKE DUPLO $run_id"
csv_in_container="/tmp/smoke-18-$run_id.csv"

check() {
    local label="$1" got="$2" expected="$3"
    local status="OK"
    if [ "$got" != "$expected" ]; then
        status="FAIL"
        fails=$((fails + 1))
    fi
    printf '[%-4s] %-52s got: %-24s expected: %s\n' "$status" "$label" "$got" "$expected"
}

sql() {
    docker compose exec -T postgres psql -U balancete -d balancete -tAc "$1" 2>/dev/null | tr -d '\r' | sed '/^$/d'
}

tinker() {
    docker compose exec -T app php artisan tinker --execute "$1" 2>/dev/null | tr -d '\r'
}

bills_of_run="counterparty in ('$unique', '$twice')"

# Idempotent: deletes only rows of this run (its account and its two bills).
cleanup() {
    local ids
    sql "delete from reconciliations where bill_id in (select id from bills where $bills_of_run)" >/dev/null
    sql "delete from bills where $bills_of_run" >/dev/null
    ids=$(sql "select id from imports where account = '$account'" | paste -sd,)
    if [ -n "$ids" ]; then
        sql "delete from reconciliations where transaction_id in (select id from transactions where import_id in ($ids))" >/dev/null
        sql "delete from transactions where import_id in ($ids)" >/dev/null
        sql "delete from imports where id in ($ids)" >/dev/null
        for id in ${ids//,/ }; do
            docker compose exec -T app rm -f "storage/app/private/imports/${id}.csv"
        done
    fi
    docker compose exec -T app rm -f "$csv_in_container"
    docker compose exec -T app php artisan queue:work redis --queue=default,llm --stop-when-empty --tries=1 >/dev/null 2>&1
}

echo "Account used: \"$account\" (dev database, cleaned up at the end)"
echo

trap 'cleanup; resume_worker' EXIT

# Two open payables: one with a single matching line, one with two equally good lines.
sql "insert into bills (counterparty, amount_cents, due_on, direction, created_at, updated_at) values
    ('$unique', 98765, '2031-03-10', 'out', now(), now()),
    ('$twice', 54321, '2031-03-20', 'out', now(), now())" >/dev/null
check "bills created, open by default" "$(sql "select string_agg(status, ',') from bills where $bills_of_run")" "open,open"

docker compose exec -T app sh -c "printf '%s\n' \
    'data;descricao;valor' \
    '12/03/2031;PIX ENVIADO [CPF] $unique;-987,65' \
    '19/03/2031;PAG BOLETO $twice;-543,21' \
    '21/03/2031;PAG BOLETO $twice;-543,21' > $csv_in_container"

import_id=$(docker compose exec -T app php artisan import:statement "$csv_in_container" --account="$account" 2>&1 \
    | sed -n 's/.*Import #\([0-9]*\) queued.*/\1/p')
docker compose exec -T app php artisan queue:work redis --queue=default --stop-when-empty --tries=1 >/dev/null 2>&1

check "import status rows_new" "$(sql "select status || ' ' || rows_new from imports where id = ${import_id:-0}")" "done 3"

check "unique bill: status after the import" "$(sql "select status from bills where counterparty = '$unique'")" "paid"
check "unique bill: method and score" \
    "$(sql "select r.method || ' ' || r.score from reconciliations r join bills b on b.id = r.bill_id where b.counterparty = '$unique'")" "exact 1.00"
check "unique bill: linked to the PIX line of 12/03" \
    "$(sql "select t.occurred_on from reconciliations r join bills b on b.id = r.bill_id join transactions t on t.id = r.transaction_id where b.counterparty = '$unique'")" "2031-03-12"

check "ambiguous bill: status after the import" "$(sql "select status from bills where counterparty = '$twice'")" "open"
check "ambiguous bill: reconciliations" \
    "$(sql "select count(*) from reconciliations r join bills b on b.id = r.bill_id where b.counterparty = '$twice'")" "0"

twice_id=$(sql "select id from bills where counterparty = '$twice'")
check "ambiguous bill: candidates for the manual choice" \
    "$(tinker "echo app(App\Actions\ReconcileBills::class)->candidates(App\Models\Bill::find(${twice_id:-0}))->count();")" "2"

# "Conciliar agora" runs the same action: still nothing automatic for the ambiguous bill.
check "reconcile again (Conciliar agora): reconciled" "$(tinker 'echo app(App\Actions\ReconcileBills::class)->handle();')" "0"

# The manual choice: the line of 21/03.
chosen=$(sql "select id from transactions where import_id = ${import_id:-0} and occurred_on = '2031-03-21'")
tinker "app(App\Actions\ReconcileBills::class)->manually(App\Models\Bill::find(${twice_id:-0}), ${chosen:-0});" >/dev/null
check "ambiguous bill after the manual choice: status" "$(sql "select status from bills where counterparty = '$twice'")" "paid"
check "ambiguous bill after the manual choice: method score" \
    "$(sql "select r.method || ' ' || r.score || ' ' || (r.transaction_id = ${chosen:-0}) from reconciliations r where r.bill_id = ${twice_id:-0}")" "manual 1.00 true"

check "unique indexes on reconciliations" \
    "$(sql "select count(*) from pg_indexes where tablename = 'reconciliations' and indexdef like 'CREATE UNIQUE INDEX%' and (indexdef like '%(transaction_id)%' or indexdef like '%(bill_id)%')")" "2"
check "a bill direction outside in/out is refused" \
    "$(sql "insert into bills (counterparty, amount_cents, due_on, direction) values ('$unique', 1, '2031-01-01', 'both')" >/dev/null 2>&1; sql "select count(*) from bills where counterparty = '$unique' and direction = 'both'")" "0"

cleanup
trap resume_worker EXIT
check "cleanup left no rows of this run" \
    "$(sql "select (select count(*) from bills where $bills_of_run) + (select count(*) from imports where account = '$account')")" "0"

echo
if [ "$fails" -eq 0 ]; then
    echo "All checks passed."
else
    echo "$fails check(s) failed."
    exit 1
fi
