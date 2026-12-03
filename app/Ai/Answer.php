<?php

namespace App\Ai;

use App\Support\Money;

/**
 * What the chat answered. Tool calls and transaction ids come from the tool handlers
 * that actually ran, never from the model text: they are the only citable source.
 */
readonly class Answer
{
    /**
     * @param  list<array{name: string, arguments: array<string, mixed>, result: array<string, mixed>}>  $toolCalls
     * @param  list<int>  $transactionIds
     */
    public function __construct(
        public string $text,
        public array $toolCalls,
        public array $transactionIds,
    ) {}

    /** True when at least one tool returned data (not an error). */
    public function hasSource(): bool
    {
        foreach ($this->toolCalls as $call) {
            if (! array_key_exists('error', $call['result'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Amounts written in the text that no tool returned: each "R$ x" must match, in
     * absolute cents, a "formatted" or "*_formatted" value of an executed tool result.
     *
     * @return list<string>
     */
    public function unverifiedAmounts(): array
    {
        $source = [];
        foreach ($this->toolCalls as $call) {
            array_walk_recursive($call['result'], function (mixed $value, int|string $key) use (&$source) {
                if (is_string($value) && ($key === 'formatted' || str_ends_with((string) $key, '_formatted'))
                    && ($cents = Money::brlToCents($value)) !== null) {
                    $source[$cents] = true;
                }
            });
        }

        $unverified = [];
        foreach (Money::brlAmountsIn($this->text) as $written) {
            $cents = Money::brlToCents($written);
            if ($cents === null || ! isset($source[$cents])) {
                $unverified[] = ltrim($written, '- ');
            }
        }

        return array_values(array_unique($unverified));
    }
}
