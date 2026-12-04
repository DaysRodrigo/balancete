<?php

namespace App\Tools;

use App\Ai\UntrustedText;
use App\Models\Bill;
use App\Support\Money;

/** Bills still open, soonest due first. The list is capped; count and total cover them all. Counterparties are masked: the output goes to an LLM. */
class OpenBills
{
    use ValidatesArguments;

    public const MAX_BILLS = 50;

    public function name(): string
    {
        return 'open_bills';
    }

    public function description(): string
    {
        return 'List the open bills (not yet paid), soonest due first, with id, counterparty, direction (out = to pay, in = to receive), '
            .'amount in cents and formatted in BRL, and due date, plus their count and total.';
    }

    /** @return array<string, mixed> */
    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'due_before' => ['type' => 'string', 'format' => 'date', 'description' => 'Optional. Only bills due on or before this day, YYYY-MM-DD.'],
            ],
            'required' => [],
        ];
    }

    /** @return array<string, mixed> */
    public function handle(array $args): array
    {
        [$args, $error] = $this->validateArguments($args, [
            'due_before' => ['string', 'date_format:Y-m-d'],
        ]);
        if ($error !== null) {
            return $error;
        }

        $open = Bill::where('status', 'open')
            ->when($args['due_before'] ?? null, fn ($q, $date) => $q->where('due_on', '<=', $date));
        $total = (int) (clone $open)->sum('amount_cents');

        return [
            'count' => (clone $open)->count(),
            'total_cents' => $total,
            'formatted' => Money::format($total),
            'bills' => $open->orderBy('due_on')->orderBy('id')->limit(self::MAX_BILLS)->get()
                ->map(fn (Bill $bill) => [
                    'id' => $bill->id,
                    'counterparty' => UntrustedText::forModel($bill->counterparty),
                    'direction' => $bill->direction,
                    'amount_cents' => $bill->amount_cents,
                    'formatted' => Money::format($bill->amount_cents),
                    'due_on' => $bill->due_on->toDateString(),
                ])->all(),
        ];
    }
}
