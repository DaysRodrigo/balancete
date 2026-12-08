<?php

namespace App\Tools;

use App\Ai\SensitiveDataMasker;
use App\Ai\UntrustedText;
use App\Models\Transaction;
use App\Support\Money;
use Illuminate\Support\Collection;

/**
 * Who received or sent the most money in a period. The counterparty is derived from
 * the description at query time (no column): aggregated in PHP, fine at MVP scale.
 */
class TopCounterparties
{
    use ValidatesArguments;

    public const DEFAULT_LIMIT = 5;

    public const MAX_LIMIT = 20;

    public const MAX_SAMPLE_IDS = 5;

    /** Statement prefixes that say how money moved, not with whom. Longest first. */
    private const PREFIXES = [
        'debito automatico',
        'ted recebida',
        'pix recebido',
        'compra cartao',
        'ted enviada',
        'pix enviado',
        'estorno pix',
        'pag boleto',
        'ted',
        'pag',
    ];

    public function name(): string
    {
        return 'top_counterparties';
    }

    public function description(): string
    {
        return 'Rank the counterparties (who was paid, or who paid) by total amount in a period, '
            .'with count, total in cents and formatted in BRL, and sample transaction ids to cite.';
    }

    /** @return array<string, mixed> */
    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                ...$this->periodProperties(),
                'direction' => $this->directionProperty('"out" for who was paid the most, "in" for who paid the most.'),
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT, 'description' => 'How many counterparties, default '.self::DEFAULT_LIMIT.'.'],
            ],
            'required' => ['from', 'to', 'direction'],
        ];
    }

    /** @return array<string, mixed> */
    public function handle(array $args): array
    {
        [$args, $error] = $this->validateArguments($args, [
            ...$this->periodRules(required: true),
            'direction' => ['required', ...$this->directionRules()],
            'limit' => ['integer', 'min:1', 'max:'.self::MAX_LIMIT],
        ]);
        if ($error !== null) {
            return $error;
        }

        $counterparties = Transaction::query()
            ->whereBetween('occurred_on', [$args['from'], $args['to']])
            ->where('direction', $args['direction'])
            ->orderByDesc('occurred_on')->orderByDesc('id')
            ->get(['id', 'description_normalized', 'amount_cents'])
            ->groupBy(fn (Transaction $t) => self::counterpartyOf($t->description_normalized))
            ->map(fn (Collection $group, string $name) => [
                'counterparty' => UntrustedText::forModel($name),
                'total_cents' => $total = (int) $group->sum('amount_cents'),
                'formatted' => Money::format($total),
                'count' => $group->count(),
                'sample_ids' => $group->take(self::MAX_SAMPLE_IDS)->pluck('id')->all(),
            ])
            ->sort(fn ($a, $b) => [$b['total_cents'], $a['counterparty']] <=> [$a['total_cents'], $b['counterparty']])
            ->take((int) ($args['limit'] ?? self::DEFAULT_LIMIT))
            ->values();

        return [
            'from' => $args['from'],
            'to' => $args['to'],
            'direction' => $args['direction'],
            'counterparties' => $counterparties->all(),
        ];
    }

    /**
     * "pix recebido 803.802.851-19 elaine serna" is "elaine serna": documents and the
     * prefix go. Takes a normalized description; a lone prefix is kept as it is.
     */
    public static function counterpartyOf(string $normalized): string
    {
        $masked = (new SensitiveDataMasker)->mask($normalized);
        $text = Transaction::normalizeDescription(preg_replace('/\[(cpf|cnpj|agencia|conta)\]/i', ' ', $masked));

        foreach (self::PREFIXES as $prefix) {
            if ($text === $prefix) {
                return $text;
            }
            if (str_starts_with($text, "$prefix ")) {
                return substr($text, strlen($prefix) + 1);
            }
        }

        // Only a document: keep its token, never the number.
        return $text !== '' ? $text : Transaction::normalizeDescription($masked);
    }
}
