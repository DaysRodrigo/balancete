#!/usr/bin/env bash
# Smoke test for the fixes from the final review (card #21): fake dataset ids, masker,
# query logs, Docker image, seed-history totals, rules on existing rows, transaction detail.
# Run from the repo root on the host: bash tests/smoke/21-review-fixes.sh
# Runs against the real dev stack (one chat question uses Ollama, ~30 s). What writes to the database runs inside a transaction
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
    'PIX 803 802 851 19 ELAINE',
    'PIX 803.802.851/19 ELAINE',
    'PIX 07 389 136 0001 85 SOARES',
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
docker compose exec -T app php artisan tinker --execute="try { DB::select('select * from transactions where id = ?', ['$marker 803.802.851-19']); } catch (Throwable \$e) { report(\$e); }" >/dev/null 2>&1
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
echo "== list_transactions total over the real MCP server (no LLM)"

mcp_call() {
    printf '%s\n' \
        '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"smoke","version":"1"}}}' \
        '{"jsonrpc":"2.0","method":"notifications/initialized"}' \
        "{\"jsonrpc\":\"2.0\",\"id\":2,\"method\":\"tools/call\",\"params\":{\"name\":\"list_transactions\",\"arguments\":$1}}" \
        | timeout 60 docker compose exec -T app php artisan mcp:start balancete 2>/dev/null | tr -d '\r' \
        | app_php -r '$r = json_decode(trim(array_slice(file("php://stdin"), -1)[0]), true); $t = json_decode($r["result"]["content"][0]["text"], true);
            echo $t["count"], " ", $t["total_cents"], " ", var_export($t["truncated"], true), " ", str_replace(" ", "_", $t["total_formatted"]);'
}
read -r all_count all_total all_cut all_fmt <<<"$(mcp_call '{"counterparty":"vivo fibra","limit":50}')"
read -r sql_count sql_total <<<"$(docker compose exec -T postgres psql -U balancete -d balancete -tAc \
    "select count(*), coalesce(sum(case when direction = 'out' then -amount_cents else amount_cents end), 0) from transactions where description_normalized like '%vivo fibra%'" | tr -d '\r' | tr '|' ' ')"
check "vivo fibra: rows listed = rows in Postgres" "$all_count" "$sql_count"
check "vivo fibra: total_cents = net sum in Postgres" "$all_total" "$sql_total"
check "vivo fibra: total_formatted" "$all_fmt" "$(app_php <<<"<?php require 'vendor/autoload.php'; echo str_replace(' ', '_', App\Support\Money::format($sql_total));")"
check "vivo fibra, limit 50: truncated" "$all_cut" "false"
read -r one_count _ one_cut _ <<<"$(mcp_call '{"counterparty":"vivo fibra","limit":1}')"
check "vivo fibra, limit 1: count / truncated" "$one_count / $one_cut" "1 / true"

echo
echo "== Chat with the real model uses the list_transactions total (informational: the model varies)"

info() { printf '[INFO] %-56s got: %-30s note: %s\n' "$1" "$2" "$3"; }
chat=$(docker compose exec -T app php artisan balancete:ask "Quanto paguei para a Vivo Fibra?" 2>&1 | tr -d '\r')
echo "    answer: $(sed -n 's/^Answer: //p' <<<"$chat" | head -1 | cut -c1-120)"
args=$(sed -n 's/^  - list_transactions \(.*\) -> ok$/\1/p' <<<"$chat" | head -1)
if [ -n "$args" ]; then
    # The total for the exact filters the model chose, recomputed without the LLM.
    tool_total=$(app_php <<<"<?php $BOOT echo ltrim((new App\Tools\ListTransactions)->handle(json_decode('$args', true))['total_formatted'], '-');")
    info "answer carries the tool total for the model's filters" "$(grep -qF "$tool_total" <<<"$chat" && echo yes || echo no)" "tool total $tool_total, filters $args"
else
    info "model called list_transactions" "no" "tools: $(sed -n 's/^  - //p' <<<"$chat" | paste -sd' ')"
fi

echo
echo "== Chat answers in the language of the question (informational: the model varies)"
check "categorizer prompt asks for the reason in pt-BR" "$(grep -c 'reason in Brazilian Portuguese' app/Ai/PrismCategorizer.php)" "1"
reason=$(docker compose exec -T app php -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); App::setLocale("en"); echo app(App\Ai\PrismCategorizer::class)->categorize("UBER *TRIP", App\Models\Category::pluck("name")->all())->reason;' 2>/dev/null | tr -d '\r')
echo "    reason (app in English): ${reason:0:140}"
info "reason written in Portuguese" "$(grep -qiE '\b(transa[cç][aã]o|descri[cç][aã]o|indica|viagem|que|uma|de)\b' <<<"$reason" && echo yes || echo no)" "the model varies"
check "prompt asks for the language of the question" "$(grep -c 'Answer in the language of the question' app/Ai/AskQuestion.php)" "1"
en=$(docker compose exec -T app php artisan balancete:ask "Which supplier did I pay the most in 2026?" 2>&1 | tr -d '\r' | sed -n 's/^Answer: //p' | head -1)
echo "    answer: ${en:0:140}"
info "English answer keeps R$ 1.234,56 amounts" "$(grep -qE 'R\$ [0-9]{1,3}(\.[0-9]{3})*,[0-9]{2}' <<<"$en" && ! grep -qE 'R\$ [0-9]{1,3}(,[0-9]{3})+\.[0-9]{2}' <<<"$en" && echo yes || echo no)" "the amount check reads only this format"

echo
echo "== Panel"

check "route admin/transactions/{record} (detail)" "$(docker compose exec -T app php artisan route:list --path=admin/transactions 2>/dev/null | grep -c 'admin/transactions/{record}')" "1"
rule_routes=$(docker compose exec -T app php artisan route:list --path=admin/category-rules 2>/dev/null | grep -o 'admin/category-rules[^ ]*' | sort -u | tr '\n' ' ' | sed 's/ $//')
check "routes under admin/category-rules (list only)" "$rule_routes" "admin/category-rules"
accounts=$(docker compose exec -T postgres psql -U balancete -d balancete -tAc "select string_agg(account, ' | ' order by account) from (select distinct account from imports) a" | tr -d '\r')
printf '[INFO] %-56s got: %s\n' "accounts the upload form offers (plus Nova conta…)" "${accounts:-none: the form starts on Nova conta}"
check "guest on /admin/category-rules is redirected" "$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8000/admin/category-rules)" "302"

echo
echo "== Language switch over real HTTP (session cookie)"

base="http://127.0.0.1:8000"
jar=$(mktemp)
check "login page, English browser, no choice yet" "$(curl -s -H 'Accept-Language: en-US,en;q=0.9' "$base/admin/login" | grep -o 'lang="[^"]*"' | head -1)" 'lang="en"'
check "login page, Portugal browser" "$(curl -s -H 'Accept-Language: pt-PT,pt;q=0.9' "$base/admin/login" | grep -o 'lang="[^"]*"' | head -1)" 'lang="pt-BR"'
check "login page, French-only browser falls back" "$(curl -s -H 'Accept-Language: fr-FR' "$base/admin/login" | grep -o 'lang="[^"]*"' | head -1)" 'lang="pt-BR"'
check "login page default language" "$(curl -s -c "$jar" -b "$jar" "$base/admin/login" | grep -o 'lang="[^"]*"' | head -1)" 'lang="pt-BR"'
check "GET /locale/en returns to the page you were on" "$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -c "$jar" -b "$jar" "$base/locale/en")" "302 $base/admin/login"
check "login page after switching to English" "$(curl -s -c "$jar" -b "$jar" "$base/admin/login" | grep -o 'lang="[^"]*"' | head -1)" 'lang="en"'
curl -s -o /dev/null -c "$jar" -b "$jar" "$base/locale/pt_BR"
check "login page after switching back" "$(curl -s -c "$jar" -b "$jar" "$base/admin/login" | grep -o 'lang="[^"]*"' | head -1)" 'lang="pt-BR"'
rm -f "$jar"
check "foreign Referer is not followed (open redirect)" "$(curl -s -o /dev/null -w '%{redirect_url}' -H 'Referer: https://evil.example/x' "$base/locale/en")" "$base/admin"
check "unknown locale" "$(curl -s -o /dev/null -w '%{http_code}' "$base/locale/fr")" "404"
check "tool error stays English under pt_BR" "$(app_php <<<"<?php $BOOT App::setLocale('pt_BR'); echo (new App\Tools\ListTransactions)->handle(['limit' => 999])['error'];")" "The limit field must not be greater than 50."
check "form validation message in pt_BR" "$(app_php <<<"<?php $BOOT App::setLocale('pt_BR'); echo Validator::make([], ['conta' => 'required'])->errors()->first();")" "O campo conta é obrigatório."
check "fixed reason shown in pt_BR" "$(app_php <<<"<?php $BOOT App::setLocale('pt_BR'); echo (new App\Models\Transaction(['category_source' => 'user', 'reason' => App\Models\Transaction::REASON_CONFIRMED]))->displayReason();")" "Confirmado pelo usuário"
check "rule reason shown in English" "$(app_php <<<"<?php $BOOT App::setLocale('en'); echo (new App\Models\Transaction(['category_source' => 'rule', 'reason' => 'Rule #7']))->displayReason(), ' | ', App::setLocale('pt_BR') ?? '', (new App\Models\Transaction(['category_source' => 'rule', 'reason' => 'Rule #7']))->displayReason();")" "Rule #7 | Regra #7"
check "LLM reason never translated" "$(app_php <<<"<?php $BOOT App::setLocale('pt_BR'); echo (new App\Models\Transaction(['category_source' => 'llm', 'reason' => 'Confirmed by the user']))->displayReason();")" "Confirmed by the user"
check "Transactions menu label in pt_BR / en" "$(app_php <<<"<?php $BOOT App::setLocale('pt_BR'); echo App\Filament\Resources\Transactions\TransactionResource::getNavigationLabel(), ' / '; App::setLocale('en'); echo App\Filament\Resources\Transactions\TransactionResource::getNavigationLabel();")" "Transações / Transactions"
check "Imports menu label in pt_BR / en" "$(app_php <<<"<?php $BOOT App::setLocale('pt_BR'); echo App\Filament\Resources\Imports\ImportResource::getNavigationLabel(), ' / '; App::setLocale('en'); echo App\Filament\Resources\Imports\ImportResource::getNavigationLabel();")" "Importações / Imports"
printf 'foo;bar\n1;2\n' > storage/app/smoke-bad.csv
check "import:statement rejects a bad header in pt_BR (CLI)" "$(docker compose exec -T app php artisan import:statement storage/app/smoke-bad.csv --account=Smoke 2>&1 | tr -d '\r' | sed 's/^ *//; s/ *$//' | grep -v '^$' | head -1)" "O cabeçalho precisa começar com data;descricao;valor."
rm -f storage/app/smoke-bad.csv
check "same rejection in English" "$(app_php <<<"<?php $BOOT App::setLocale('en'); try { app(App\Actions\ImportStatement::class)->handle(base_path('composer.json'), 'Smoke', 'x.csv'); } catch (Illuminate\Validation\ValidationException \$e) { echo collect(\$e->errors())->flatten()->first(); }")" "The header must start with data;descricao;valor."
check "Bills menu label in pt_BR / en" "$(app_php <<<"<?php $BOOT App::setLocale('pt_BR'); echo App\Filament\Resources\Bills\BillResource::getNavigationLabel(), ' / '; App::setLocale('en'); echo App\Filament\Resources\Bills\BillResource::getNavigationLabel();")" "Contas / Bills"
check "Rules menu label in pt_BR / en" "$(app_php <<<"<?php $BOOT App::setLocale('pt_BR'); echo App\Filament\Resources\CategoryRules\CategoryRuleResource::getNavigationLabel(), ' / '; App::setLocale('en'); echo App\Filament\Resources\CategoryRules\CategoryRuleResource::getNavigationLabel();")" "Regras / Rules"
check "Questions menu label in pt_BR / en" "$(app_php <<<"<?php $BOOT App::setLocale('pt_BR'); echo App\Filament\Pages\Questions::getNavigationLabel(), ' / '; App::setLocale('en'); echo App\Filament\Pages\Questions::getNavigationLabel();")" "Perguntas / Questions"
check "every __() key has a pt_BR translation" "$(docker compose exec -T app php artisan test --filter=TranslationKeysTest 2>&1 | grep -c 'passed')" "1"
check "manual reconcile of a non-candidate, pt_BR / en (rolled back)" "$(app_php <<<"<?php $BOOT DB::beginTransaction(); \$b = App\Models\Bill::create(['counterparty' => 'Smoke', 'amount_cents' => 1, 'due_on' => now()]); foreach (['pt_BR', 'en'] as \$l) { App::setLocale(\$l); try { app(App\Actions\ReconcileBills::class)->manually(\$b, 0); } catch (Illuminate\Validation\ValidationException \$e) { echo collect(\$e->errors())->flatten()->first(), ' | '; } } DB::rollBack();")" "Escolha uma das transações candidatas. | Pick one of the candidate transactions. | "

echo
echo "== Static analysis (Larastan level 5 + dead-code detector)"
check "phpstan analyse finds no errors" "$(docker compose exec -T app ./vendor/bin/phpstan analyse --no-progress --memory-limit=1G --error-format=raw 2>/dev/null | grep -c '^/')" "0"
check "Larastan and dead-code detector are the official packages" "$(grep -A8 -E '"name": "(larastan/larastan|shipmonk/dead-code-detector)"' composer.lock | grep -cE 'github.com/(larastan/larastan|shipmonk-rnd/dead-code-detector)\.git')" "2"

echo
echo "== Docs"

check "LICENSE is MIT, 2026, with the author" "$(head -3 LICENSE | grep -c -e '^MIT License$' -e '^Copyright (c) 2026 Rodrigo Dias$')" "2"
check "composer.json declares the same license" "$(grep -o '"license": "[^"]*"' composer.json)" '"license": "MIT"'
broken=$(grep -o '](\([^)#:]*\))' README.md | sed 's/^](//; s/)$//' | sort -u | while read -r f; do [ -e "$f" ] || echo "$f"; done | paste -sd' ')
check "README local links that point nowhere" "${broken:-none}" "none"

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
 6. Importações > Enviar extrato: Conta is a list with the accounts above plus "Nova conta…".
    Picking "Nova conta…" shows "Nome da nova conta" (required). Send test.csv again to an existing
    account: the import shows all rows as duplicated (dedup unchanged).
 7. Labels: the Criar regra modal button says "Criar regra"; the transaction detail says "ID";
    Contas > Conciliar manualmente has a "Conciliar" button; Conciliar agora with nothing to match
    says "Nenhuma conta conciliada" (1: "1 conta conciliada", more: "N contas conciliadas").
 8. With the browser in English (or a private window with English first), the panel opens in English;
    in Portuguese, in pt-BR. User menu (top right): "English" switches the panel to English and stays on the same page;
    the same item then says "Português". Leave a required field empty in a form: the message
    follows the chosen language.
 9. In English, Transactions: menu, tabs (Review/All), columns, filters, Confirm/Correct/Create rule
    and their modals and notifications are all in English; Reason shows "Rule #N" and
    "Confirmed by the user". Back in Português, the same screen is all in pt-BR. Old rows confirmed
    before this change keep "Confirmado pelo usuário" in both languages (stored text, dev data only).
10. In English, Imports: menu, "Upload statement", columns, status badges, the upload form
    (Statement (CSV), Account, New account…, New account name) and the "Statement received"
    notification are in English; switching back shows them all in pt-BR on the next page load.
11. In English, Bills: menu, Reconcile now (and its count notice), New bill, columns, To pay/To receive,
    Open/Paid, the bill form (an amount of 0 shows the English error), Reconcile manually with its
    description, tooltip and Reconcile button.
12. In English, Rules: menu, columns (Pattern, Category, Created at) and the Delete modal text.
13. In English, Questions: menu, title, field, placeholder and Ask button; after a question, the
    Answer and Sources blocks, tool labels and lines ("(N transactions)") are in English.
    Ask in English: the answer comes in English with amounts as R$ 1.234,56; ask in Portuguese: in Portuguese.
    Stop Ollama (docker compose stop ollama) and ask: the error notice follows the language.
14. Transactions on a 1366 px wide window or wider: the table fits with Confirm, Correct and Create rule,
    with no side scroll. The Correct modal button says "Correct" ("Corrigir" in Portuguese).
TXT

[ "$fails" -eq 0 ]
