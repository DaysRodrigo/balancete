#!/usr/bin/env bash
# Smoke test for card #14: the read-only MCP server, spoken to over stdio as a client would.
# Run from the repo root on the host: bash tests/smoke/14-mcp.sh
# Needs the stack up. No LLM involved: takes a few seconds. Uses the dev database and the fake dataset only.
# It does not wipe anything: history.csv goes in under a unique account, labeled with its
# "categoria" column, and only those rows are removed at the end.

cd "$(dirname "$0")/../.." || exit 1

fails=0
account="Smoke Bank 14 $(date +%s)"
from="2026-07-01"
to="2026-12-31"

check() {
    local label="$1" got="$2" expected="$3" ok="$4"
    local status="OK"
    if [ "$ok" != "yes" ]; then
        status="FAIL"
        fails=$((fails + 1))
    fi
    printf '[%-4s] %-44s got: %-28s expected: %s\n' "$status" "$label" "$got" "$expected"
}

sql() {
    docker compose exec -T postgres psql -U balancete -d balancete -tAc "$1" 2>/dev/null | tr -d '\r' | sed '/^$/d'
}

# Reads JSON-RPC lines on stdin, prints one value per line (PHP in the container, nothing on the host).
# $1: PHP expression over $r (the response with id = $2), e.g. '$r["result"]["serverInfo"]["name"]'.
json_get() {
    docker compose exec -T app php -r '
        foreach (file("php://stdin") as $line) {
            $r = json_decode($line, true);
            if (($r["id"] ?? null) === (int) $argv[1]) { echo json_encode(eval("return ".$argv[2].";"), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL; }
        }' "$2" "$1" 2>&1 | tr -d '\r'
}

# Idempotent: deletes only rows of this run's account, so running it twice is harmless.
cleanup() {
    local ids
    ids=$(sql "select id from imports where account = '$account'" | paste -sd,)
    if [ -n "$ids" ]; then
        sql "delete from transactions where import_id in ($ids)" >/dev/null
        sql "delete from imports where id in ($ids)" >/dev/null
    fi
}

echo "Account used: \"$account\" (dev database, cleaned up at the end)"
echo

trap cleanup EXIT
seeded=$(docker compose exec -T -e SMOKE_ACCOUNT="$account" app php artisan tinker --execute '
$account = getenv("SMOKE_ACCOUNT");
$import = App\Models\Import::create(["file_name" => "history.csv", "file_hash" => hash("sha256", $account), "account" => $account, "status" => "done"]);
$categories = App\Models\Category::pluck("id", "name");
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
    ]);
}
echo "seeded=", count($rows), PHP_EOL;
' 2>&1 | tr -d '\r' | sed -n 's/^seeded=//p')
expected_seeded=$(tail -n +2 evals/dataset/history.csv | grep -c .)
check "history rows stored with their category" "${seeded:-error}" "$expected_seeded" "$([ "$seeded" = "$expected_seeded" ] && echo yes)"

# The number the MCP call should return, straight from the app tool.
transport_total=$(docker compose exec -T app php artisan tinker --execute \
    "echo (new App\Tools\SumByCategory)->handle(['from' => '$from', 'to' => '$to', 'category' => 'Transporte'])['formatted'];" 2>/dev/null | tr -d '\r')
echo

# One stdio session: what an MCP client (e.g. Claude Code) sends.
out=$(printf '%s\n' \
    '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"smoke","version":"1"}}}' \
    '{"jsonrpc":"2.0","method":"notifications/initialized"}' \
    '{"jsonrpc":"2.0","id":2,"method":"tools/list"}' \
    "{\"jsonrpc\":\"2.0\",\"id\":3,\"method\":\"tools/call\",\"params\":{\"name\":\"sum_by_category\",\"arguments\":{\"from\":\"$from\",\"to\":\"$to\",\"category\":\"Transporte\"}}}" \
    "{\"jsonrpc\":\"2.0\",\"id\":4,\"method\":\"tools/call\",\"params\":{\"name\":\"sum_by_category\",\"arguments\":{\"from\":\"$from\",\"to\":\"$to\",\"category\":\"Inexistente\"}}}" \
    '{"jsonrpc":"2.0","id":5,"method":"tools/call","params":{"name":"delete_transactions","arguments":{}}}' \
    | timeout 60 docker compose exec -T app php artisan mcp:start balancete 2>/dev/null | tr -d '\r')

responses=$(printf '%s\n' "$out" | grep -c '"jsonrpc"')
check "responses received (5 requests, 1 notification)" "$responses" "5" "$([ "$responses" = 5 ] && echo yes)"

name=$(printf '%s\n' "$out" | json_get '$r["result"]["serverInfo"]["name"]' 1)
check "initialize: server name" "$name" '"balancete"' "$([ "$name" = '"balancete"' ] && echo yes)"
caps=$(printf '%s\n' "$out" | json_get 'implode(",", array_keys($r["result"]["capabilities"]))' 1)
check "initialize: capabilities" "$caps" '"tools" only' "$([ "$caps" = '"tools"' ] && echo yes)"

tools=$(printf '%s\n' "$out" | json_get 'implode(",", array_column($r["result"]["tools"], "name"))' 2)
check "tools/list: tool names" "$(printf '%s' "$tools" | cut -c1-28)..." "the 4 query tools" \
    "$([ "$tools" = '"sum_by_category,list_transactions,top_counterparties,open_bills"' ] && echo yes)"
readonly_count=$(printf '%s\n' "$out" | json_get 'count(array_filter($r["result"]["tools"], fn ($t) => ($t["annotations"]["readOnlyHint"] ?? false) === true && ($t["annotations"]["destructiveHint"] ?? true) === false))' 2)
check "tools/list: read-only, not destructive" "$readonly_count" "4" "$([ "$readonly_count" = 4 ] && echo yes)"
max_limit=$(printf '%s\n' "$out" | json_get 'array_column($r["result"]["tools"], "inputSchema", "name")["list_transactions"]["properties"]["limit"]["maximum"]' 2)
check "tools/list: list_transactions limit maximum" "$max_limit" "20" "$([ "$max_limit" = 20 ] && echo yes)"

sum_error=$(printf '%s\n' "$out" | json_get '$r["result"]["isError"]' 3)
check "sum_by_category Transporte: isError" "$sum_error" "false" "$([ "$sum_error" = false ] && echo yes)"
formatted=$(printf '%s\n' "$out" | json_get 'json_decode($r["result"]["content"][0]["text"], true)["formatted"]' 3 | tr -d '"')
check "sum_by_category Transporte: formatted" "$formatted" "${transport_total:-tool total} (app tool)" \
    "$([ -n "$formatted" ] && [ "$formatted" = "$transport_total" ] && echo yes)"

bad_error=$(printf '%s\n' "$out" | json_get '$r["result"]["isError"]' 4)
check "invalid category: isError" "$bad_error" "true" "$([ "$bad_error" = true ] && echo yes)"
options=$(printf '%s\n' "$out" | json_get 'in_array("Transporte", json_decode($r["result"]["content"][0]["text"], true)["valid_options"] ?? [])' 4)
check "invalid category: valid_options lists Transporte" "$options" "true" "$([ "$options" = true ] && echo yes)"

unknown=$(printf '%s\n' "$out" | json_get '$r["error"]["message"] ?? "no error"' 5)
check "unknown tool (delete_transactions)" "$(printf '%s' "$unknown" | cut -c1-28)" "JSON-RPC error, not found" \
    "$(printf '%s' "$unknown" | grep -q 'not found' && echo yes)"

routes=$(docker compose exec -T app php artisan route:list 2>/dev/null | tr -d '\r' | grep -ci 'mcp')
check "HTTP routes for MCP" "${routes:-0}" "0 (stdio only)" "$([ "${routes:-0}" = 0 ] && echo yes)"

# Cleanup: only what this run created (the trap also runs it on an early exit or Ctrl+C).
cleanup
echo
check "cleanup left no rows for this account" "$(sql "select count(*) from imports where account = '$account'")" "0" \
    "$([ "$(sql "select count(*) from imports where account = '$account'")" = 0 ] && echo yes)"

echo
if [ "$fails" -eq 0 ]; then
    echo "All checks passed."
else
    echo "$fails check(s) failed."
    exit 1
fi
