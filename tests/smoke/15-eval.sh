#!/usr/bin/env bash
# Smoke test for card #15: eval:categorize with the real Ollama, few-shot off and on.
# Run from the repo root on the host: bash tests/smoke/15-eval.sh
# Needs the stack up and the chat and embedding models pulled. Uses the fake dataset only.
# Takes several minutes on CPU (2 runs x 150 embeddings + 50 rows each).
# The eval rolls its own data back: the database must end exactly as it started.
# The two runs ARE appended to today's evals/results/<date>.json on purpose: they are real results.

cd "$(dirname "$0")/../.." || exit 1

fails=0

check() {
    local label="$1" got="$2" expected="$3" ok="$4"
    local status="OK"
    if [ "$ok" != "yes" ]; then
        status="FAIL"
        fails=$((fails + 1))
    fi
    printf '[%-4s] %-44s got: %-28s expected: %s\n' "$status" "$label" "$got" "$expected"
}

info() {
    printf '[INFO] %-44s got: %-28s note: %s\n' "$1" "$2" "$3"
}

sql() {
    docker compose exec -T postgres psql -U balancete -d balancete -tAc "$1" 2>/dev/null | tr -d '\r' | sed '/^$/d'
}

counts() {
    sql "select (select count(*) from transactions) || '/' || (select count(*) from imports) || '/' || (select count(*) from llm_calls)"
}

# Number of runs in the results file, or one field of the run at offset $2 from the end (-1 = last).
runs() {
    docker compose exec -T app php -r '$f = $argv[1]; echo is_file($f) ? count(json_decode(file_get_contents($f), true)) : 0;' "$1" 2>/dev/null | tr -d '\r'
}
field() {
    docker compose exec -T app php -r '$r = json_decode(file_get_contents($argv[1]), true); echo json_encode($r[count($r) + (int) $argv[2]][$argv[3]] ?? null);' "$1" "$2" "$3" 2>/dev/null | tr -d '\r'
}
in_unit() { awk -v a="$1" 'BEGIN { exit !(a ~ /^[0-9.]+$/ && a >= 0 && a <= 1) }' && echo yes; }

today=$(docker compose exec -T app php artisan tinker --execute 'echo now()->format("Y-m-d");' 2>/dev/null | tr -d '\r')
file="evals/results/$today.json"
before_counts=$(counts)
before_runs=$(runs "$file")
echo "Results file: $file ($before_runs runs before)"
echo "transactions/imports/llm_calls before: $before_counts"
echo

# Warm-up: load the chat model so the first row is not spent loading it (30 s per call).
chat_model=$(docker compose exec -T app php artisan tinker --execute 'echo config("services.ollama.chat_model");' 2>/dev/null | tr -d '\r')
warm=$(curl -s -o /dev/null -w '%{http_code}' --max-time 180 http://127.0.0.1:11434/api/generate \
    -d "{\"model\": \"$chat_model\", \"prompt\": \"\"}")
check "chat model warm-up ($chat_model)" "${warm:-error}" "200" "$([ "$warm" = "200" ] && echo yes)"
echo

for mode in off on; do
    start=$(date +%s)
    out=$(docker compose exec -T app php artisan eval:categorize --fewshot=$mode 2>&1)
    status=$?
    out=$(printf '%s' "$out" | tr -d '\r')
    elapsed=$(( $(date +%s) - start ))
    printf '%s\n' "$out" | grep -E '^\| (Accuracy|Review queue|Auto-accepted|Mean LLM latency|Tokens)' | sed 's/^/    /'
    check "fewshot=$mode exit code" "$status" "0" "$([ "$status" = 0 ] && echo yes)"
    info "fewshot=$mode time (s)" "$elapsed" "wall time of the whole run"
    echo
done

after_runs=$(runs "$file")
check "runs appended to today's file" "$before_runs -> $after_runs" "$before_runs -> $((before_runs + 2))" "$([ "$after_runs" = $((before_runs + 2)) ] && echo yes)"

for offset in -2 -1; do
    fewshot=$(field "$file" $offset fewshot)
    expected_fewshot=$([ $offset = -2 ] && echo false || echo true)
    accuracy=$(field "$file" $offset accuracy)
    history=$(field "$file" $offset history_count)
    test=$(field "$file" $offset test_count)
    check "run $offset: fewshot" "$fewshot" "$expected_fewshot" "$([ "$fewshot" = "$expected_fewshot" ] && echo yes)"
    check "run $offset: accuracy" "$accuracy" "between 0 and 1" "$(in_unit "$accuracy")"
    check "run $offset: history / test rows" "$history / $test" "150 / 50" "$([ "$history/$test" = "150/50" ] && echo yes)"
done

# No description reaches the file: the first test descriptions must not appear in it.
leaked=0
while IFS=';' read -r _ description _; do
    grep -qF "\"$description\"" "$file" && leaked=$((leaked + 1))
done < <(tail -n +2 evals/dataset/test.csv | head -10)
check "test descriptions in the results file" "$leaked" "0" "$([ "$leaked" = 0 ] && echo yes)"

after_counts=$(counts)
check "transactions/imports/llm_calls unchanged" "$after_counts" "$before_counts" "$([ "$after_counts" = "$before_counts" ] && echo yes)"

echo
if [ "$fails" -eq 0 ]; then
    echo "All checks passed."
else
    echo "$fails check(s) failed."
    exit 1
fi
