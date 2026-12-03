<?php

use App\Tools\ListTransactions;
use App\Tools\OpenBills;
use App\Tools\SumByCategory;
use App\Tools\TopCounterparties;
use Database\Seeders\CategorySeeder;

dataset('tools', [
    'sum_by_category' => [new SumByCategory, 'sum_by_category'],
    'list_transactions' => [new ListTransactions, 'list_transactions'],
    'top_counterparties' => [new TopCounterparties, 'top_counterparties'],
    'open_bills' => [new OpenBills, 'open_bills'],
]);

/** A valid value for every parameter any tool declares. */
const VALID_ARGS = [
    'from' => '2026-07-01',
    'to' => '2026-07-31',
    'category' => 'Transporte',
    'counterparty' => 'uber',
    'min_amount' => '1',
    'max_amount' => '100',
    'direction' => 'out',
    'limit' => 5,
    'due_before' => '2026-12-31',
];

beforeEach(fn () => (new CategorySeeder)->run());

it('exposes a name, a description and an object schema', function (object $tool, string $name) {
    $schema = $tool->parameters();

    expect($tool->name())->toBe($name)
        ->and($tool->description())->toBeString()->not->toBeEmpty()
        ->and($schema['type'])->toBe('object')
        ->and($schema['properties'])->toBeArray()
        ->and($schema['required'])->toBeArray()
        ->and(array_diff($schema['required'], array_keys($schema['properties'])))->toBe([]);

    foreach ($schema['properties'] as $property) {
        expect($property)->toHaveKeys(['type', 'description'])
            ->and($property['type'])->toBeIn(['string', 'integer']);
    }
})->with('tools');

it('accepts every parameter its schema declares', function (object $tool) {
    $args = array_intersect_key(VALID_ARGS, $tool->parameters()['properties']);

    expect(array_keys($args))->toEqualCanonicalizing(array_keys($tool->parameters()['properties']))
        ->and($tool->handle($args))->not->toHaveKey('error');
})->with('tools');

it('rejects a parameter its schema does not declare, listing the valid ones', function (object $tool) {
    $args = [...array_intersect_key(VALID_ARGS, array_flip($tool->parameters()['required'])), 'sql' => 'drop table bills'];

    $result = $tool->handle($args);

    expect($result['error'])->toBeString()
        ->and($result['valid_options'])->toEqualCanonicalizing(array_keys($tool->parameters()['properties']));
})->with('tools');

it('treats a null optional parameter as absent', function (object $tool) {
    $args = array_intersect_key(VALID_ARGS, array_flip($tool->parameters()['required']));
    $optional = array_diff(array_keys($tool->parameters()['properties']), $tool->parameters()['required']);

    expect($tool->handle([...$args, ...array_fill_keys($optional, null)]))->not->toHaveKey('error');
})->with('tools');

it('declares the enums the LLM must choose from', function () {
    expect((new TopCounterparties)->parameters()['properties']['direction']['enum'])->toBe(['in', 'out'])
        ->and((new ListTransactions)->parameters()['properties']['direction']['enum'])->toBe(['in', 'out'])
        ->and((new SumByCategory)->parameters()['properties']['category']['enum'])
        ->toEqualCanonicalizing([...CategorySeeder::CATEGORIES['income'], ...CategorySeeder::CATEGORIES['expense']]);
});

it('validates the period the same way in every tool that takes one', function (object $tool, array $period, string $field) {
    $required = array_intersect_key(VALID_ARGS, array_flip($tool->parameters()['required']));

    $result = $tool->handle([...$required, ...$period]);

    expect($result['error'])->toBeString()
        ->and($result['details'])->toHaveKey($field);
})->with([
    'sum_by_category' => [new SumByCategory],
    'list_transactions' => [new ListTransactions],
    'top_counterparties' => [new TopCounterparties],
])->with([
    'not a date' => [['from' => 'last month', 'to' => '2026-07-31'], 'from'],
    'impossible date' => [['from' => '2026-02-30', 'to' => '2026-07-31'], 'from'],
    'brazilian format' => [['from' => '01/07/2026', 'to' => '2026-07-31'], 'from'],
    'from after to' => [['from' => '2026-08-01', 'to' => '2026-07-31'], 'to'],
    'over 366 days' => [['from' => '2025-01-01', 'to' => '2026-01-03'], 'to'],
]);

it('accepts a period of exactly 366 days', function () {
    expect((new SumByCategory)->handle(['from' => '2024-01-01', 'to' => '2024-12-31']))->not->toHaveKey('error');
});

it('answers a parameter of the wrong type with an error, never an exception', function (object $tool) {
    $required = array_intersect_key(VALID_ARGS, array_flip($tool->parameters()['required']));

    foreach (array_keys($tool->parameters()['properties']) as $name) {
        foreach ([['x'], true, false, (object) []] as $bad) {
            expect($tool->handle([...$required, $name => $bad]))->toHaveKey('error');
        }
    }
})->with('tools');

it('does not echo a long unknown parameter name back', function () {
    $result = (new OpenBills)->handle([str_repeat('a', 500) => 1]);

    expect(strlen($result['error']))->toBeLessThan(100);
});
