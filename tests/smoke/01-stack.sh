#!/usr/bin/env bash
# Smoke test for card #1: Docker Compose stack + Laravel 12 + Pest.
# Run from the repo root on the host: bash tests/smoke/01-stack.sh
# Uses only docker compose and curl. No real data involved.

cd "$(dirname "$0")/../.." || exit 1

fails=0

check() {
    local label="$1" got="$2" expected="$3"
    local status="OK"
    if [ "$got" != "$expected" ]; then
        status="FAIL"
        fails=$((fails + 1))
    fi
    printf '[%-4s] %-42s got: %-12s expected: %s\n' "$status" "$label" "$got" "$expected"
}

for service in app postgres redis ollama; do
    running=$(docker compose ps --status running --services 2>/dev/null | grep -cx "$service")
    check "container $service running" "$running" "1"
done

pg_ready=$(docker compose exec -T postgres pg_isready -U balancete -d balancete >/dev/null 2>&1 && echo yes || echo no)
check "postgres accepts connections" "$pg_ready" "yes"

vector_available=$(docker compose exec -T postgres psql -U balancete -d balancete -tAc \
    "select count(*) from pg_available_extensions where name = 'vector'" 2>/dev/null | tr -d '[:space:]')
check "postgres has vector extension available" "$vector_available" "1"

vector_installed=$(docker compose exec -T postgres psql -U balancete -d balancete -tAc \
    "select count(*) from pg_extension where extname = 'vector'" 2>/dev/null | tr -d '[:space:]')
check "vector extension installed (migration)" "$vector_installed" "1"

testing_db=$(docker compose exec -T postgres psql -U balancete -d balancete -tAc \
    "select count(*) from pg_database where datname = 'balancete_testing'" 2>/dev/null | tr -d '[:space:]')
check "testing database exists" "$testing_db" "1"

redis_ping=$(docker compose exec -T redis redis-cli ping 2>/dev/null | tr -d '[:space:]')
check "redis PING" "$redis_ping" "PONG"

ollama_version=$(curl -s -o /dev/null -w '%{http_code}' http://localhost:11434/api/version)
check "ollama GET /api/version (HTTP)" "$ollama_version" "200"

app_up=$(curl -s -o /dev/null -w '%{http_code}' http://localhost:8000/up)
check "app GET /up (HTTP)" "$app_up" "200"

tests_exit=$(docker compose exec -T app php artisan test >/dev/null 2>&1; echo $?)
check "php artisan test (exit code)" "$tests_exit" "0"

echo
if [ "$fails" -eq 0 ]; then
    echo "All checks passed."
else
    echo "$fails check(s) failed."
    exit 1
fi
