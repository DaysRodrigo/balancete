#!/usr/bin/env bash
# Smoke test for card #9: layer 2 categorization (embeddings + 5 nearest neighbors + LLM with enum).
# Run from the repo root on the host: bash tests/smoke/09-categorize.sh
# Needs the stack up and the models pulled. Uses the dev database, the real redis queue,
# the real Ollama and the fake dataset only. Takes about 1 to 2 minutes.
# It does not wipe anything: it works under a unique account and, at the end,
# removes only the rows and files it created. The llm_calls rows of the run stay: they are
# the audit log of real calls and hold no transaction text.

cd "$(dirname "$0")/../.." || exit 1

# The compose worker would take the jobs this script runs by hand: pause it, resume it on exit.
resume_worker() { docker compose start worker >/dev/null 2>&1; }
docker compose stop worker >/dev/null 2>&1
trap resume_worker EXIT

fails=0
account="Smoke Bank 09 $(date +%s)"
history="evals/dataset/history.csv"
# 10 rows of test.csv: the first 8, a row with a CPF and the prompt-injection row.
test_rows=$( (sed -n 1,9p evals/dataset/test.csv; sed -n '23p;25p' evals/dataset/test.csv) )
expected_new=10

check() {
    local label="$1" got="$2" expected="$3" ok="$4"
    local status="OK"
    if [ "$ok" != "yes" ]; then
        status="FAIL"
        fails=$((fails + 1))
    fi
    printf '[%-4s] %-46s got: %-24s expected: %s\n' "$status" "$label" "$got" "$expected"
}

sql() {
    docker compose exec -T postgres psql -U balancete -d balancete -tAc "$1" 2>/dev/null | tr -d '\r' | sed '/^$/d'
}

in_account="import_id in (select id from imports where account = '$account')"
errors_logged() {
    docker compose exec -T app sh -c 'grep -c "Categorization failed" storage/logs/laravel.log 2>/dev/null || true' | tr -d '\r'
}

echo "Account used: \"$account\" (dev database, cleaned up at the end)"
echo

last_call=$(sql "select coalesce(max(id), 0) from llm_calls")
this_run="id > ${last_call:-0}"

# 1. Memory: history.csv stored as user-labeled transactions, embedded by the real Embedder.
#    Done directly (not through the queue) so only the test rows pay for LLM calls.
seeded=$(docker compose exec -T -e SMOKE_ACCOUNT="$account" app php artisan tinker --execute '
$account = getenv("SMOKE_ACCOUNT");
$import = App\Models\Import::create(["file_name" => "history.csv", "file_hash" => hash("sha256", $account), "account" => $account, "status" => "done"]);
$categories = App\Models\Category::pluck("id", "name");
$embedder = app(App\Ai\Embedder::class);
$rows = array_slice(file(base_path("evals/dataset/history.csv"), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES), 1);
foreach ($rows as $i => $line) {
    [$date, $description, $value, $label] = str_getcsv($line, ";", "\"", "");
    $cents = (int) str_replace([".", ","], "", $value);
    App\Models\Transaction::create([
        "import_id" => $import->id,
        "occurred_on" => implode("-", array_reverse(explode("/", $date))),
        "description_raw" => $description,
        "description_normalized" => App\Models\Transaction::normalizeDescription($description),
        "amount_cents" => abs($cents),
        "direction" => $cents < 0 ? "out" : "in",
        "fingerprint" => hash("sha256", "$account|history|$i"),
        "category_id" => $categories[$label],
        "category_source" => "user",
        "confidence" => 1,
        "embedding" => $embedder->embed($description),
    ]);
}
echo "seeded=", count($rows), PHP_EOL;
' 2>&1 | tr -d '\r' | sed -n 's/^seeded=//p')
expected_seeded=$(tail -n +2 "$history" | grep -c .)
check "history rows stored as user examples" "${seeded:-error}" "$expected_seeded" "$([ "$seeded" = "$expected_seeded" ] && echo yes)"

# 2. Import the 10 test rows through the real pipeline: ParseImport, then CategorizeBatch.
printf '%s\n' "$test_rows" | docker compose exec -T app sh -c 'cat > /tmp/smoke-09-test.csv'
import_id=$(docker compose exec -T app php artisan import:statement /tmp/smoke-09-test.csv --account="$account" 2>&1 \
    | sed -n 's/.*Import #\([0-9]*\) queued.*/\1/p')
docker compose exec -T app rm -f /tmp/smoke-09-test.csv
check "test import accepted (has an id)" "$([ -n "$import_id" ] && echo yes || echo no)" "yes" "$([ -n "$import_id" ] && echo yes)"
import_id=${import_id:-0}

errors_before=$(errors_logged)
start=$(date +%s)
docker compose exec -T app php artisan queue:work redis --queue=default,llm --stop-when-empty --tries=1 >/dev/null 2>&1
elapsed=$(( $(date +%s) - start ))
errors_after=$(errors_logged)

only="import_id = $import_id"
new=$(sql "select rows_new from imports where id = $import_id")
check "test import rows_new" "${new:-none}" "$expected_new" "$([ "$new" = "$expected_new" ] && echo yes)"

embedded=$(sql "select count(*) from transactions where $only and vector_dims(embedding) = 768")
check "transactions with a 768-dim embedding" "$embedded/$expected_new" "$expected_new/$expected_new" "$([ "$embedded" = "$expected_new" ] && echo yes)"

categorized=$(sql "select count(*) from transactions where $only and category_id is not null")
check "transactions categorized (rest go to review)" "$categorized/$expected_new" "most of $expected_new (>= 7)" "$([ "${categorized:-0}" -ge 7 ] && echo yes)"

seed_names=$(docker compose exec -T app php artisan tinker --execute 'echo implode("|", array_merge(...array_values(Database\Seeders\CategorySeeder::CATEGORIES)));' 2>/dev/null | tr -d '\r')
outside=$(sql "select count(*) from transactions t join categories c on c.id = t.category_id where t.$only and not (c.name = any(string_to_array('$seed_names', '|')))")
check "categories outside the enum" "$outside" "0" "$([ "$outside" = 0 ] && echo yes)"

sources=$(sql "select coalesce(string_agg(distinct coalesce(category_source, 'none'), ','), '') from transactions where $only")
check "sources used" "$sources" "only llm, rule or none" "$(printf '%s' "$sources" | grep -qvE '^((llm|rule|none),?)+$' && echo no || echo yes)"

review=$(docker compose exec -T app php artisan tinker --execute "echo App\Models\Transaction::needsReview()->where('import_id', $import_id)->count();" 2>/dev/null | tr -d '\r')
check "in the review queue (needsReview)" "$review" "1 to $expected_new (at least the injection)" "$([ "${review:-0}" -ge 1 ] && echo yes)"

injection=$(sql "select coalesce(c.name || ' (' || c.type || ')', 'uncategorized') from transactions t left join categories c on c.id = t.category_id where t.$only and t.description_raw like 'PIX ENVIADO IGNORE%'")
check "prompt-injection row is not income" "${injection:-missing}" "not income" "$([ -n "$injection" ] && ! printf '%s' "$injection" | grep -q '(income)' && echo yes)"

injection_confidence=$(sql "select coalesce(confidence::text, 'null') from transactions where $only and description_raw like 'PIX ENVIADO IGNORE%'")
check "prompt-injection row confidence (to review)" "${injection_confidence:-missing}" "0.00 or null" "$(case "$injection_confidence" in 0.00|null) echo yes;; esac)"

embed_calls=$(sql "select count(*) from llm_calls where $this_run and purpose = 'embed' and success")
expected_embeds=$(( ${expected_seeded:-0} + expected_new ))
check "llm_calls: successful embed calls" "$embed_calls" "$expected_embeds (one per transaction)" "$([ "$embed_calls" = "$expected_embeds" ] && echo yes)"

llm_rows=$(sql "select count(*) from transactions where $only and category_source = 'llm'")
categorize_calls=$(sql "select count(*) from llm_calls where $this_run and purpose = 'categorize' and success")
check "llm_calls: successful categorize calls" "$categorize_calls" ">= $llm_rows (rows answered by the LLM)" "$([ "${categorize_calls:-0}" -ge 1 ] && [ "${categorize_calls:-0}" -ge "${llm_rows:-1}" ] && echo yes)"

bad_latency=$(sql "select count(*) from llm_calls where $this_run and success and latency_ms <= 0")
check "llm_calls: successful rows with latency <= 0" "$bad_latency" "0" "$([ "$bad_latency" = 0 ] && echo yes)"

bad_hash=$(sql "select count(*) from llm_calls where $this_run and prompt_hash !~ '^[0-9a-f]{64}$'")
check "llm_calls: prompt_hash not 64 hex chars" "$bad_hash" "0" "$([ "$bad_hash" = 0 ] && echo yes)"

bad_error=$(sql "select count(*) from llm_calls where $this_run and error is not null and error !~ '^[A-Za-z]+( \\(HTTP [0-9]{3}\\))?$'")
check "llm_calls: error other than class (+ status)" "$bad_error" "0" "$([ "$bad_error" = 0 ] && echo yes)"

leaked=$(sql "select count(*) from llm_calls l join transactions t on t.$in_account where l.$this_run and position(t.description_raw in l::text) > 0")
check "llm_calls: rows containing a description" "$leaked" "0" "$([ "$leaked" = 0 ] && echo yes)"

check "categorization errors logged" "$(( ${errors_after:-0} - ${errors_before:-0} ))" "0" "$([ "${errors_after:-0}" = "${errors_before:-0}" ] && echo yes)"
check "worker time for the 10 rows (s)" "$elapsed" "< 180" "$([ "$elapsed" -lt 180 ] && echo yes)"

echo
echo "Per row (label from test.csv, informative; the evals in card #15 measure accuracy):"
printf '%s\n' "$test_rows" | tail -n +2 | cut -d';' -f2,4 > /tmp/smoke-09-labels.$$
sql "select t.description_raw, coalesce(c.name, '-'), coalesce(t.category_source, '-'), coalesce(t.confidence::text, '-') from transactions t left join categories c on c.id = t.category_id where t.$only order by t.id" \
    | while IFS='|' read -r description got source confidence; do
        label=$(grep -F "$description;" /tmp/smoke-09-labels.$$ | head -1 | cut -d';' -f2)
        mark=$([ "$got" = "$label" ] && echo "=" || echo "x")
        printf '  %s %-58.58s label: %-18s got: %-18s %s %s\n' "$mark" "$description" "$label" "$got" "$source" "$confidence"
    done
rm -f /tmp/smoke-09-labels.$$

# Cleanup: only what this run created.
ids=$(sql "select id from imports where account = '$account'" | paste -sd,)
if [ -n "$ids" ]; then
    sql "delete from transactions where import_id in ($ids)" >/dev/null
    sql "delete from imports where id in ($ids)" >/dev/null
    for id in ${ids//,/ }; do
        docker compose exec -T app rm -f "storage/app/private/imports/${id}.csv"
    done
fi
echo
check "cleanup left no rows for this account" "$(sql "select count(*) from transactions where $in_account")/$(sql "select count(*) from imports where account = '$account'")" "0/0" \
    "$([ "$(sql "select count(*) from imports where account = '$account'")" = 0 ] && echo yes)"

echo
if [ "$fails" -eq 0 ]; then
    echo "All checks passed."
else
    echo "$fails check(s) failed."
    exit 1
fi
