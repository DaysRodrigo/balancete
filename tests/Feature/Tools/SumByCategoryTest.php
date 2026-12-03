<?php

use App\Models\Category;
use App\Models\Transaction;
use App\Support\Money;
use App\Tools\SumByCategory;

beforeEach(fn () => importHistoryDataset());

/** Expected totals straight from the CSV: expense categories count money out, income ones money in. */
function csvSums(string $from, string $to): array
{
    $types = Category::pluck('type', 'name');
    $sums = [];
    foreach (historyRows() as $row) {
        if ($row['date'] < $from || $row['date'] > $to) {
            continue;
        }
        $sign = $types[$row['categoria']] === 'expense' ? -1 : 1;
        $sums[$row['categoria']]['total'] = ($sums[$row['categoria']]['total'] ?? 0) + $sign * $row['cents'];
        $sums[$row['categoria']]['count'] = ($sums[$row['categoria']]['count'] ?? 0) + 1;
    }

    return $sums;
}

it('sums every category exactly as the dataset does', function (string $from, string $to) {
    $result = (new SumByCategory)->handle(['from' => $from, 'to' => $to]);
    $expected = csvSums($from, $to);

    expect($result)->not->toHaveKey('error')
        ->and(collect($result['categories'])->pluck('category')->sort()->values()->all())
        ->toBe(collect(array_keys($expected))->sort()->values()->all());

    foreach ($result['categories'] as $row) {
        expect($row['total_cents'])->toBe($expected[$row['category']]['total'])
            ->and($row['count'])->toBe($expected[$row['category']]['count'])
            ->and($row['formatted'])->toBe(Money::format($row['total_cents']));
    }

    $in = collect(historyRows())->filter(fn ($r) => $r['date'] >= $from && $r['date'] <= $to && $r['cents'] > 0)->sum('cents');
    $out = collect(historyRows())->filter(fn ($r) => $r['date'] >= $from && $r['date'] <= $to && $r['cents'] < 0)->sum('cents');
    expect($result['money_in_cents'])->toBe($in)
        ->and($result['money_out_cents'])->toBe(-$out);
})->with([
    'whole history' => ['2026-07-01', '2026-12-31'],
    'august' => ['2026-08-01', '2026-08-31'],
    'one day' => ['2026-07-01', '2026-07-01'],
]);

it('returns one category total with the most recent transaction ids for citation', function () {
    $result = (new SumByCategory)->handle(['from' => '2026-07-01', 'to' => '2026-12-31', 'category' => 'Transporte']);
    $ids = Transaction::whereRelation('category', 'name', 'Transporte')
        ->orderByDesc('occurred_on')->orderByDesc('id')->pluck('id')->all();

    expect($result['category'])->toBe('Transporte')
        ->and($result['type'])->toBe('expense')
        ->and($result['total_cents'])->toBe(csvSums('2026-07-01', '2026-12-31')['Transporte']['total'])
        ->and($result['count'])->toBe(11)
        ->and($result['transaction_ids'])->toBe($ids);
});

it('caps the cited ids at 20', function () {
    $result = (new SumByCategory)->handle(['from' => '2026-07-01', 'to' => '2026-12-31', 'category' => 'Vendas']);

    expect($result['count'])->toBe(50)
        ->and($result['transaction_ids'])->toHaveCount(20)
        ->and($result['transaction_ids_truncated'])->toBeTrue();
});

it('matches the category name ignoring case and accents', function () {
    $result = (new SumByCategory)->handle(['from' => '2026-07-01', 'to' => '2026-12-31', 'category' => 'alimentacao']);

    expect($result['category'])->toBe('Alimentação');
});

it('puts uncategorized transactions in a "Sem categoria" bucket with their net cash flow', function () {
    $in = Transaction::where('direction', 'in')->whereRelation('category', 'name', 'Vendas')->orderBy('id')->first();
    $out = Transaction::where('direction', 'out')->whereRelation('category', 'name', 'Transporte')->orderBy('id')->first();
    Transaction::whereKey([$in->id, $out->id])->update(['category_id' => null, 'category_source' => null]);

    $result = (new SumByCategory)->handle(['from' => '2026-07-01', 'to' => '2026-12-31']);
    $bucket = collect($result['categories'])->firstWhere('category', 'Sem categoria');

    expect($bucket['type'])->toBeNull()
        ->and($bucket['count'])->toBe(2)
        ->and($bucket['total_cents'])->toBe($in->amount_cents - $out->amount_cents);
});

it('rejects an unknown category listing the valid ones', function () {
    $result = (new SumByCategory)->handle(['from' => '2026-07-01', 'to' => '2026-12-31', 'category' => 'Lazer']);

    expect($result['error'])->toBeString()
        ->and($result['valid_options'])->toEqualCanonicalizing(Category::pluck('name')->all());
});

it('requires the period', function () {
    $result = (new SumByCategory)->handle([]);

    expect($result['error'])->toBeString()
        ->and($result['details'])->toHaveKeys(['from', 'to']);
});
