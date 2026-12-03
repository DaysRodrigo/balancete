#!/usr/bin/env bash
# Smoke test for card #6: the real Embedder and Categorizer (Prism + Ollama) bound in the container.
# Run from the repo root on the host: bash tests/smoke/06-ai.sh
# Needs the stack up and the models pulled (qwen2.5:3b, nomic-embed-text).
# Runs through artisan tinker inside the app container; only fake descriptions; writes nothing.

cd "$(dirname "$0")/../.." || exit 1

fails=0

check() {
    local label="$1" got="$2" expected="$3" ok="$4"
    local status="OK"
    if [ "$ok" != "yes" ]; then
        status="FAIL"
        fails=$((fails + 1))
    fi
    printf '[%-4s] %-44s got: %-22s expected: %s\n' "$status" "$label" "$got" "$expected"
}

out=$(docker compose exec -T app php artisan tinker --execute '
$categories = array_merge(...array_values(Database\Seeders\CategorySeeder::CATEGORIES));

$t = hrtime(true);
$vector = app(App\Ai\Embedder::class)->embed("PAG BOLETO ENEL");
echo "embedder=", get_class(app(App\Ai\Embedder::class)), PHP_EOL;
echo "dims=", count($vector), PHP_EOL;
echo "embed_ms=", intdiv(hrtime(true) - $t, 1000000), PHP_EOL;

$t = hrtime(true);
$result = app(App\Ai\Categorizer::class)->categorize("PAG BOLETO ENEL", $categories);
echo "categorizer=", get_class(app(App\Ai\Categorizer::class)), PHP_EOL;
echo "category=", $result->category, PHP_EOL;
echo "in_enum=", in_array($result->category, $categories, true) ? "yes" : "no", PHP_EOL;
echo "confidence=", $result->confidence, PHP_EOL;
echo "reason=", str_replace("\n", " ", $result->reason), PHP_EOL;
echo "categorize_ms=", intdiv(hrtime(true) - $t, 1000000), PHP_EOL;
' 2>&1 | tr -d '\r')

val() { printf '%s\n' "$out" | sed -n "s/^$1=//p" | head -1; }

if [ -z "$(val dims)" ]; then
    echo "The app did not answer. Output:"
    printf '%s\n' "$out"
    exit 1
fi

embedder=$(val embedder); categorizer=$(val categorizer)
dims=$(val dims); category=$(val category); in_enum=$(val in_enum); confidence=$(val confidence)

check "Embedder bound to" "${embedder##*\\}" "PrismEmbedder" "$([ "${embedder##*\\}" = PrismEmbedder ] && echo yes)"
check "embedding dimensions" "$dims" "768" "$([ "$dims" = 768 ] && echo yes)"
check "Categorizer bound to" "${categorizer##*\\}" "PrismCategorizer" "$([ "${categorizer##*\\}" = PrismCategorizer ] && echo yes)"
check "category of 'PAG BOLETO ENEL' in enum" "$category" "one of the 11 (Energia)" "$in_enum"
check "category is the expected one" "$category" "Energia" "$([ "$category" = Energia ] && echo yes)"
check "confidence between 0 and 1" "$confidence" "0 <= c <= 1" \
    "$(awk -v c="$confidence" 'BEGIN { print (c != "" && c >= 0 && c <= 1) ? "yes" : "no" }')"

echo
echo "reason:        $(val reason)"
echo "embed time:    $(val embed_ms) ms"
echo "categorize:    $(val categorize_ms) ms (first call may include model load)"

echo
if [ "$fails" -eq 0 ]; then
    echo "All checks passed."
else
    echo "$fails check(s) failed."
    exit 1
fi
