#!/usr/bin/env bash
# Smoke test for the fixes from the final review (card #21): fake dataset ids, masker,
# query logs, Docker image, seed-history totals, rules on existing rows, transaction detail.
# Run from the repo root on the host: bash tests/smoke/21-review-fixes.sh
# Runs against the real dev stack. What writes to the database runs inside a transaction
# that is rolled back; seed-history is idempotent. Visual checks stay with the user (end).

cd "$(dirname "$0")/../.." || exit 1

fails=0

check() {
    local label="$1" got="$2" expected="$3"
    local status="OK"
    if [ "$got" != "$expected" ]; then
        status="FAIL"
        fails=$((fails + 1))
    fi
    printf '[%-4s] %-56s got: %-30s expected: %s\n' "$status" "$label" "$got" "$expected"
}

# Runs PHP (stdin or args) inside the app container; scripts that need Laravel start with $BOOT.
app_php() { docker compose exec -T app php "$@" 2>/dev/null | tr -d '\r'; }
BOOT='require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();'

echo "== Fake CPF/CNPJ in the dataset"

tmp="/tmp/smoke-dataset-$$"
docker compose exec -T app php artisan dataset:generate --output="$tmp" >/dev/null 2>&1
same=$(docker compose exec -T app sh -c "cmp -s $tmp/history.csv evals/dataset/history.csv && cmp -s $tmp/test.csv evals/dataset/test.csv && echo same || echo different; rm -rf $tmp" | tr -d '\r')
check "committed CSVs match a fresh dataset:generate" "$same" "same"

ids=$(app_php <<'PHP'
<?php
function valid(string $d): bool {
    $w = strlen($d) === 11
        ? [[10, 9, 8, 7, 6, 5, 4, 3, 2], [11, 10, 9, 8, 7, 6, 5, 4, 3, 2]]
        : [[5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2], [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]];
    foreach ($w as $weights) {
        $sum = 0;
        foreach ($weights as $i => $x) { $sum += (int) $d[$i] * $x; }
        if ((int) $d[count($weights)] !== ($sum % 11 < 2 ? 0 : 11 - $sum % 11)) { return false; }
    }
    return true;
}
$text = implode('', array_map('file_get_contents', glob('evals/dataset/*.csv')));
preg_match_all('~\d{3}\.\d{3}\.\d{3}-\d{2}|\d{2}\.\d{3}\.\d{3}/\d{4}-\d{2}~', $text, $m);
$valid = count(array_filter($m[0], fn ($id) => valid(preg_replace('/\D/', '', $id))));
echo count($m[0]), ' ', $valid;
PHP
)
check "CPF/CNPJ found in evals/dataset" "${ids% *}" "20"
check "of those, with valid check digits" "${ids#* }" "0"

echo
echo "== Masker"

masked=$(app_php <<'PHP'
<?php
require 'vendor/autoload.php';
$m = new App\Ai\SensitiveDataMasker;
foreach ([
    'PIX 803 802 851 18 ELAINE',
    'PIX 803.802.851/18 ELAINE',
    'PIX 07 389 136 0001 84 SOARES',
    'TED CONTA 12.345-6 JOAO',
    'TED CC 1.234.567-8',
    'TED CONTA 12345-6, MARIA',
    'PAG CONTA 1.234,56',
    'RECARGA 11 98765 4321',
] as $text) { echo $m->mask($text), "\n"; }
PHP
)
mapfile -t out <<<"$masked"
check "CPF with spaces" "${out[0]}" "PIX [CPF] ELAINE"
check "CPF with slash before the check digits" "${out[1]}" "PIX [CPF] ELAINE"
check "CNPJ with spaces" "${out[2]}" "PIX [CNPJ] SOARES"
check "account with a thousands dot" "${out[3]}" "TED CONTA [CONTA] JOAO"
check "account with two dots" "${out[4]}" "TED CC [CONTA]"
check "account followed by a comma" "${out[5]}" "TED CONTA [CONTA], MARIA"
check "amount after CONTA stays readable" "${out[6]}" "PAG CONTA 1.234,56"
check "phone number stays readable" "${out[7]}" "RECARGA 11 98765 4321"

echo
echo "== Failed queries in the log"

marker="SMOKE$(date +%s)"
docker compose exec -T app php artisan tinker --execute="try { DB::select('select * from transactions where id = ?', ['$marker 803.802.851-18']); } catch (Throwable \$e) { report(\$e); }" >/dev/null 2>&1
last=$(docker compose exec -T app tail -n 1 storage/logs/laravel.log | tr -d '\r')
check "last log line is the sanitized message" "$(grep -o 'Database query failed.' <<<"$last")" "Database query failed."
check "last log line has the SQL with placeholders" "$(grep -c 'where id = ?' <<<"$last")" "1"
check "bound value in the log (occurrences)" "$(docker compose exec -T app grep -c "$marker" storage/logs/laravel.log | tr -d '\r')" "0"

echo
echo "== Docker image"

check "phpredis version in the app image" "$(app_php -r 'echo phpversion("redis");')" "6.3.0"
check "Dockerfile pins phpredis" "$(grep -c 'pecl install redis-6.3.0' Dockerfile)" "1"
check "app reaches Redis (PING)" "$(app_php <<<"<?php $BOOT echo var_export(Illuminate\Support\Facades\Redis::ping(), true);")" "true"
check "git trusts /var/www/html (safe.directory)" "$(docker compose exec -T app git config --system --get-all safe.directory | tr -d '\r')" "/var/www/html"
check "git status in the container: dubious ownership" "$(docker compose exec -T app git status 2>&1 | grep -c 'dubious ownership')" "0"

echo
echo "== seed-history totals (needs Ollama only for missing embeddings)"

docker compose exec -T app php artisan balancete:seed-history >/dev/null 2>&1
totals=$(app_php <<<"<?php $BOOT \$i = App\Models\Import::where('account', App\Console\Commands\SeedHistoryCommand::ACCOUNT)->get(); echo \$i->count(), ' ', \$i->map(fn (\$x) => \"\$x->rows_read/\$x->rows_new/\$x->rows_duplicated/\$x->rows_failed\")->implode(',');")
check "history imports in the dev database" "${totals% *}" "1"
check "history import read/new/duplicated/failed" "${totals#* }" "150/150/0/0"

echo
echo "== New rule on existing transactions (rolled back)"

rule=$(app_php <<PHP
<?php $BOOT
use App\Models\{Category, CategoryRule, Import, Transaction};
DB::beginTransaction();
\$cat = Category::where('type', 'expense')->first();
\$other = Category::where('type', 'expense')->where('id', '!=', \$cat->id)->first();
\$import = Import::create(['file_name' => 'smoke.csv', 'file_hash' => bin2hex(random_bytes(32)), 'account' => 'Smoke']);
\$make = fn (string \$d, array \$l) => Transaction::create(['import_id' => \$import->id, 'occurred_on' => '2026-07-15', 'description_raw' => \$d,
    'description_normalized' => Transaction::normalizeDescription(\$d), 'amount_cents' => 1000, 'direction' => 'out',
    'fingerprint' => bin2hex(random_bytes(32)), ...\$l]);
\$llm = \$make('SMOKE RULE ALPHA 1', ['category_id' => \$other->id, 'category_source' => 'llm', 'confidence' => 0.5]);
\$none = \$make('SMOKE RULE ALPHA 2', []);
\$user = \$make('SMOKE RULE ALPHA 3', ['category_id' => \$other->id, 'category_source' => 'user', 'confidence' => 1]);
\$changed = CategoryRule::create(['pattern' => 'smoke rule alpha', 'category_id' => \$cat->id])->applyToExisting();
echo \$changed, ' ', \$llm->fresh()->category_source, ' ', \$none->fresh()->category_source, ' ', \$user->fresh()->category_source, ' ', \$llm->fresh()->import->account;
DB::rollBack();
echo ' ', CategoryRule::where('pattern', 'smoke rule alpha')->count();
PHP
)
read -r changed src_llm src_none src_user account leftover <<<"$rule"
check "transactions changed by the new rule" "$changed" "2"
check "LLM guess becomes" "$src_llm" "rule"
check "uncategorized becomes" "$src_none" "rule"
check "user label stays" "$src_user" "user"
check "transaction -> import -> account (detail Conta)" "$account" "Smoke"
check "smoke rule left in the database after rollback" "$leftover" "0"

echo
echo "== Panel"

check "route admin/transactions/{record} (detail)" "$(docker compose exec -T app php artisan route:list --path=admin/transactions 2>/dev/null | grep -c 'admin/transactions/{record}')" "1"
rule_routes=$(docker compose exec -T app php artisan route:list --path=admin/category-rules 2>/dev/null | grep -o 'admin/category-rules[^ ]*' | sort -u | tr '\n' ' ' | sed 's/ $//')
check "routes under admin/category-rules (list only)" "$rule_routes" "admin/category-rules"
check "guest on /admin/category-rules is redirected" "$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8000/admin/category-rules)" "302"

echo
if [ "$fails" -eq 0 ]; then echo "All checks passed."; else echo "$fails check(s) failed."; fi

cat <<'TXT'

Visual checks (by hand, at http://127.0.0.1:8000/admin):
 1. Transações > Todas: a row with Origem "Usuário" has no Confirmar; LLM and Regra rows have it.
 2. Open any transaction (or a cited id in Perguntas): the detail shows Confiança and Conta,
    with Confirmar and Corrigir at the top. Confirm there: Origem becomes Usuário and Confirmar disappears.
 3. Corrigir in the detail: pick another category; the detail shows it with Origem Usuário.
 4. Criar regra on an LLM row that has look-alikes: the modal says it also applies to imported rows;
    after saving, the notification says how many transactions changed and those rows show Origem Regra.
 5. Menu Regras (last item): pattern, category and date of each rule, search by pattern, no "Nova regra".
    Excluir a rule: the modal says labeled transactions keep their category; the rule leaves the list
    and those transactions still show Origem Regra in Transações.
TXT

[ "$fails" -eq 0 ]
