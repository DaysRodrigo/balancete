#!/usr/bin/env bash
# Smoke test for card #16: eval:questions with the real Ollama, on the 15 questions.
# Run from the repo root on the host: bash tests/smoke/16-questions.sh
# Needs the stack up and the chat model pulled. Uses the fake dataset only.
# Takes a few minutes on CPU (15 questions, up to 4 chat steps each).
# The eval rolls its own data back: the database must end exactly as it started.
# The run IS appended to today's evals/results/<date>.json on purpose: it is a real result.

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

# Number of runs in the results file, or one field of the last run.
runs() {
    docker compose exec -T app php -r '$f = $argv[1]; echo is_file($f) ? count(json_decode(file_get_contents($f), true)) : 0;' "$1" 2>/dev/null | tr -d '\r'
}
field() {
    docker compose exec -T app php -r '$r = json_decode(file_get_contents($argv[1]), true); echo json_encode(end($r)[$argv[2]] ?? null);' "$1" "$2" 2>/dev/null | tr -d '\r'
}
in_unit() { awk -v a="$1" 'BEGIN { exit !(a ~ /^[0-9.]+$/ && a >= 0 && a <= 1) }' && echo yes; }

today=$(docker compose exec -T app php artisan tinker --execute 'echo now()->format("Y-m-d");' 2>/dev/null | tr -d '\r')
file="evals/results/$today.json"
before_counts=$(counts)
before_runs=$(runs "$file")
echo "Results file: $file ($before_runs runs before)"
echo "transactions/imports/llm_calls before: $before_counts"
echo

# Warm-up: load the chat model so the first question is not spent loading it.
chat_model=$(docker compose exec -T app php artisan tinker --execute 'echo config("services.ollama.chat_model");' 2>/dev/null | tr -d '\r')
warm=$(curl -s -o /dev/null -w '%{http_code}' --max-time 180 http://127.0.0.1:11434/api/generate \
    -d "{\"model\": \"$chat_model\", \"prompt\": \"\"}")
check "chat model warm-up ($chat_model)" "${warm:-error}" "200" "$([ "$warm" = "200" ] && echo yes)"
echo

start=$(date +%s)
out=$(docker compose exec -T app php artisan eval:questions 2>&1)
status=$?
out=$(printf '%s' "$out" | tr -d '\r')
elapsed=$(( $(date +%s) - start ))
printf '%s\n' "$out" | grep -E '^\| (Right tool|Right value|Both|Mean LLM latency|Tokens|q[0-9])' | sed 's/^/    /'
check "eval:questions exit code" "$status" "0" "$([ "$status" = 0 ] && echo yes)"
info "time (s)" "$elapsed" "wall time of the whole run"
echo

after_runs=$(runs "$file")
check "run appended to today's file" "$before_runs -> $after_runs" "$before_runs -> $((before_runs + 1))" "$([ "$after_runs" = $((before_runs + 1)) ] && echo yes)"

eval_name=$(field "$file" eval)
count=$(field "$file" question_count)
today_frozen=$(field "$file" today)
check "last run: eval" "$eval_name" '"questions"' "$([ "$eval_name" = '"questions"' ] && echo yes)"
check "last run: question_count" "$count" "15" "$([ "$count" = 15 ] && echo yes)"
check "last run: frozen today" "$today_frozen" '"2026-12-31"' "$([ "$today_frozen" = '"2026-12-31"' ] && echo yes)"
for metric in tool_accuracy value_accuracy both_accuracy; do
    value=$(field "$file" $metric)
    check "last run: $metric" "$value" "between 0 and 1" "$(in_unit "$value")"
done

# No question text reaches the file.
leaked=$(docker compose exec -T app php -r '
    $json = file_get_contents($argv[1]);
    $n = 0;
    foreach (json_decode(file_get_contents("evals/questions.json"), true) as $q) {
        $n += str_contains($json, $q["question"]) ? 1 : 0;
    }
    echo $n;' "$file" 2>/dev/null | tr -d '\r')
check "question texts in the results file" "$leaked" "0" "$([ "$leaked" = 0 ] && echo yes)"

after_counts=$(counts)
check "transactions/imports/llm_calls unchanged" "$after_counts" "$before_counts" "$([ "$after_counts" = "$before_counts" ] && echo yes)"

echo
if [ "$fails" -eq 0 ]; then
    echo "All checks passed."
else
    echo "$fails check(s) failed."
    exit 1
fi
