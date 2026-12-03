<?php

namespace App\Tools;

use App\Ai\SensitiveDataMasker;
use App\Models\Transaction;
use App\Support\Money;
use Closure;

/** Transactions matching optional filters, most recent first. Descriptions are masked: the output goes to an LLM. */
class ListTransactions
{
    use ValidatesArguments;

    public const DEFAULT_LIMIT = 20;

    public const MAX_LIMIT = 50;

    public const MAX_COUNTERPARTY_LENGTH = 100;

    public function name(): string
    {
        return 'list_transactions';
    }

    public function description(): string
    {
        return 'List bank transactions, most recent first, with id, date, description, amount in cents and formatted in BRL, '
            .'direction and category. All filters are optional.';
    }

    /** @return array<string, mixed> */
    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                ...$this->periodProperties(),
                'category' => $this->categoryProperty('Only this category.'),
                'counterparty' => ['type' => 'string', 'description' => 'Text the description contains, e.g. a company or person name. Case and accents are ignored.'],
                'min_amount' => ['type' => 'string', 'description' => 'Minimum absolute amount in reais, dot as decimal separator, e.g. "1234.56".'],
                'max_amount' => ['type' => 'string', 'description' => 'Maximum absolute amount in reais, dot as decimal separator, e.g. "1234.56".'],
                'direction' => $this->directionProperty('"in" for money received, "out" for money spent.'),
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT, 'description' => 'How many transactions, default '.self::DEFAULT_LIMIT.'.'],
            ],
            'required' => [],
        ];
    }

    /** @return array<string, mixed> */
    public function handle(array $args): array
    {
        [$args, $error] = $this->validateArguments($args, [
            ...$this->periodRules(required: false),
            'category' => $this->categoryRules(),
            'counterparty' => ['string', 'max:'.self::MAX_COUNTERPARTY_LENGTH],
            'min_amount' => [$this->amountRule()],
            'max_amount' => [$this->amountRule(), function (string $attribute, mixed $value, Closure $fail) use ($args) {
                $min = Money::reaisToCents($args['min_amount'] ?? null);
                $max = Money::reaisToCents($value);
                if ($min !== null && $max !== null && $max < $min) {
                    $fail('The max_amount must be greater than or equal to min_amount.');
                }
            }],
            'direction' => $this->directionRules(),
            'limit' => ['integer', 'min:1', 'max:'.self::MAX_LIMIT],
        ]);
        if ($error !== null) {
            return $error;
        }

        $query = Transaction::query()
            ->with('category:id,name')
            ->when($args['from'] ?? null, fn ($q, $from) => $q->where('occurred_on', '>=', $from))
            ->when($args['to'] ?? null, fn ($q, $to) => $q->where('occurred_on', '<=', $to))
            ->when($args['category'] ?? null, fn ($q, $name) => $q->where('category_id', $this->findCategory($name)->id))
            ->when($args['counterparty'] ?? null, fn ($q, $text) => $q->where(
                'description_normalized', 'like', '%'.addcslashes(Transaction::normalizeDescription($text), '%_\\').'%'))
            // isset, not when(): a zero amount is a real bound.
            ->when(isset($args['min_amount']), fn ($q) => $q->where('amount_cents', '>=', Money::reaisToCents($args['min_amount'])))
            ->when(isset($args['max_amount']), fn ($q) => $q->where('amount_cents', '<=', Money::reaisToCents($args['max_amount'])))
            ->when($args['direction'] ?? null, fn ($q, $direction) => $q->where('direction', $direction));

        $masker = new SensitiveDataMasker;
        $limit = (int) ($args['limit'] ?? self::DEFAULT_LIMIT);

        $transactions = $query->orderByDesc('occurred_on')->orderByDesc('id')->limit($limit)->get()
            ->map(fn (Transaction $t) => [
                'id' => $t->id,
                'date' => $t->occurred_on->toDateString(),
                'description' => $masker->mask($t->description_raw),
                'amount_cents' => $t->amount_cents,
                'formatted' => Money::format($t->direction === 'out' ? -$t->amount_cents : $t->amount_cents),
                'direction' => $t->direction,
                'category' => $t->category?->name,
            ]);

        return ['count' => $transactions->count(), 'transactions' => $transactions->all()];
    }

    private function amountRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            if (Money::reaisToCents($value) === null) {
                $fail("The {$attribute} must be an amount in reais with a dot and at most 2 decimals, e.g. \"1234.56\".");
            }
        };
    }
}
