<?php

namespace App\Tools;

use App\Models\Category;
use App\Models\Transaction;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;

/**
 * Totals per category in a period. A category total is net from its own point of
 * view: an expense category counts money out minus money in (a refund lowers it),
 * an income category the opposite. Uncategorized rows show their net cash flow.
 */
class SumByCategory
{
    use ValidatesArguments;

    public const UNCATEGORIZED = 'Sem categoria';

    public const MAX_IDS = 20;

    public function name(): string
    {
        return 'sum_by_category';
    }

    public function description(): string
    {
        return 'Sum the transactions of a period per category (amounts in cents and formatted in BRL). '
            .'With "category", returns only that total plus the ids of its most recent transactions, to cite.';
    }

    /** @return array<string, mixed> */
    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                ...$this->periodProperties(),
                'category' => $this->categoryProperty('Optional. Only this category.'),
            ],
            'required' => ['from', 'to'],
        ];
    }

    /** @return array<string, mixed> */
    public function handle(array $args): array
    {
        [$args, $error] = $this->validateArguments($args, [
            ...$this->periodRules(required: true),
            'category' => $this->categoryRules(),
        ]);
        if ($error !== null) {
            return $error;
        }

        $period = Transaction::query()->whereBetween('occurred_on', [$args['from'], $args['to']]);

        if (isset($args['category'])) {
            return $this->oneCategory($period, $this->findCategory($args['category']), $args);
        }

        $totals = (clone $period)
            ->selectRaw('category_id, direction, count(*) as transactions, sum(amount_cents) as cents')
            ->groupBy('category_id', 'direction')
            ->get();
        $categories = Category::whereIn('id', $totals->pluck('category_id')->filter())->get()->keyBy('id');

        $rows = $totals->groupBy(fn ($total) => $total->category_id ?? 0)
            ->map(function ($group, int $categoryId) use ($categories) {
                $category = $categories[$categoryId] ?? null;
                $in = (int) $group->where('direction', 'in')->sum('cents');
                $out = (int) $group->where('direction', 'out')->sum('cents');
                $total = $category?->type === 'expense' ? $out - $in : $in - $out;

                return [
                    'category' => $category->name ?? self::UNCATEGORIZED,
                    'type' => $category?->type,
                    'total_cents' => $total,
                    'formatted' => Money::format($total),
                    'count' => (int) $group->sum('transactions'),
                ];
            })
            // Largest first, "Sem categoria" last.
            ->sort(fn ($a, $b) => [$a['type'] === null, $b['total_cents']] <=> [$b['type'] === null, $a['total_cents']])
            ->values();

        $in = (int) $totals->where('direction', 'in')->sum('cents');
        $out = (int) $totals->where('direction', 'out')->sum('cents');

        return [
            'from' => $args['from'],
            'to' => $args['to'],
            'categories' => $rows->all(),
            'money_in_cents' => $in,
            'money_in_formatted' => Money::format($in),
            'money_out_cents' => $out,
            'money_out_formatted' => Money::format($out),
        ];
    }

    /** @return array<string, mixed> */
    private function oneCategory(Builder $period, Category $category, array $args): array
    {
        $transactions = $period->where('category_id', $category->id);
        $in = (int) (clone $transactions)->where('direction', 'in')->sum('amount_cents');
        $out = (int) (clone $transactions)->where('direction', 'out')->sum('amount_cents');
        $total = $category->type === 'expense' ? $out - $in : $in - $out;
        $count = (clone $transactions)->count();

        return [
            'from' => $args['from'],
            'to' => $args['to'],
            'category' => $category->name,
            'type' => $category->type,
            'total_cents' => $total,
            'formatted' => Money::format($total),
            'count' => $count,
            'transaction_ids' => $transactions->orderByDesc('occurred_on')->orderByDesc('id')
                ->limit(self::MAX_IDS)->pluck('id')->all(),
            'transaction_ids_truncated' => $count > self::MAX_IDS,
        ];
    }
}
