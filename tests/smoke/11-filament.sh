#!/usr/bin/env bash
# Smoke test for card #11: Filament panel (review queue, corrections, rule suggestion).
# Run from the repo root on the host: bash tests/smoke/11-filament.sh
# Read-only: it creates no user and no data. The visual checks stay with the user (steps at the end).

cd "$(dirname "$0")/../.." || exit 1

fails=0
base="http://127.0.0.1:8000"

check() {
    local label="$1" got="$2" expected="$3"
    local status="OK"
    if [ "$got" != "$expected" ]; then
        status="FAIL"
        fails=$((fails + 1))
    fi
    printf '[%-4s] %-52s got: %-28s expected: %s\n' "$status" "$label" "$got" "$expected"
}

code() { curl -s -o /dev/null -w '%{http_code}' "$1"; }

routes=$(docker compose exec -T app php artisan route:list --path=admin 2>/dev/null)
has_route() { grep -q "$1" <<<"$routes" && echo yes || echo no; }

login=$(curl -s "$base/admin/login")

check "GET /admin/login" "$(code "$base/admin/login")" "200"
check "login page language" "$(grep -o 'lang="pt-BR"' <<<"$login" | head -1)" 'lang="pt-BR"'
check "login page has the pt-BR label Senha" "$(grep -q 'Senha' <<<"$login" && echo yes || echo no)" "yes"
check "guest on /admin/transactions is redirected" "$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' "$base/admin/transactions")" "302 $base/admin/login"
check "Filament JS asset is served" "$(code "$base/js/filament/filament/app.js")" "200"
check "route admin/imports" "$(has_route 'admin/imports ')" "yes"
check "route admin/imports/create" "$(has_route 'admin/imports/create')" "yes"
check "route admin/transactions" "$(has_route 'admin/transactions ')" "yes"
users=$(docker compose exec -T postgres psql -U balancete -d balancete -tAc 'select count(*) from users' | tr -d '\r')
printf '[INFO] %-52s got: %-28s reference: %s\n' "users in the dev database" "$users" ">= 1 to log in (step 1 below)"

echo
if [ "$fails" -eq 0 ]; then echo "All checks passed."; else echo "$fails check(s) failed."; fi

cat <<'TXT'

Visual checks (by hand, fake data only):
 1. Create the admin user (asks name, e-mail, password; nothing is stored in the repo):
      docker compose exec app php artisan make:filament-user
 2. Keep the workers running for the import and the categorization:
      docker compose exec app php artisan queue:work redis --queue=default,llm
 3. Open http://127.0.0.1:8000/admin and log in. Menu in Portuguese: Transações, Importações.
 4. Importações > Enviar extrato: send evals/dataset/history.csv (or a small fake CSV) with any account.
    Expect "Extrato recebido" and the import going Na fila > Processando > Concluída with the counters.
    Send a .txt or a CSV with the wrong header: the error shows under the file field.
 5. Transações, aba Revisar: only rows without category or LLM below 0,7. Date dd/mm/aaaa,
    value "-R$ 1.234,56" for money out, Origem Regra/LLM/Usuário, Confiança with comma.
 6. Confirmar on a row: it leaves Revisar, Origem becomes Usuário, Confiança 1,00.
    Corrigir: pick any category; same result with the new category.
 7. Confirm or correct 3 rows with the same description to the same category:
    a "Criar regra?" notification appears; its button opens the rule form with the pattern filled in.
 8. Criar regra with a pattern of 1 or 2 letters: error under Padrão. A valid one saves.
TXT

[ "$fails" -eq 0 ]
