<?php

use App\Actions\LoadEvalDataset;
use App\Console\Commands\EvalQuestionsCommand;
use App\Models\Bill;
use App\Tools\ListTransactions;
use App\Tools\OpenBills;
use App\Tools\SumByCategory;
use App\Tools\TopCounterparties;
use Database\Seeders\CategorySeeder;

/*
 * The answer key of evals/questions.json, checked against the tools themselves on the
 * same dataset the eval loads. Where the expected cents must be, per tool:
 * - sum_by_category with "category": total_cents; without it: money_in_cents or money_out_cents.
 * - list_transactions: the largest amount_cents among the listed transactions.
 * - top_counterparties: total_cents of the first (top) counterparty.
 * - open_bills: total_cents (the bills of evals/dataset/bills.csv).
 */

const QUESTIONS_JSON = __DIR__.'/../../../evals/questions.json';

function evalQuestions(): array
{
    return json_decode(file_get_contents(QUESTIONS_JSON), true, flags: JSON_THROW_ON_ERROR);
}

beforeEach(function () {
    $this->seed(CategorySeeder::class);
    fakeEmbedder();
    $load = app(LoadEvalDataset::class);
    $load->handle(base_path('evals/dataset/history.csv'), EvalQuestionsCommand::HISTORY_ACCOUNT, asHistory: true, embed: false);
    $load->handle(base_path('evals/dataset/test.csv'), EvalQuestionsCommand::TEST_ACCOUNT, asHistory: true, embed: false);
    $load->bills(base_path('evals/dataset/bills.csv'));
});

it('has 17 questions with unique ids, one per tool at least', function () {
    $questions = evalQuestions();
    $tools = array_count_values(array_column($questions, 'expected_tool'));

    expect($questions)->toHaveCount(17)
        ->and(array_unique(array_column($questions, 'id')))->toHaveCount(17)
        ->and(array_keys($tools))->toEqualCanonicalizing(['sum_by_category', 'list_transactions', 'top_counterparties', 'open_bills'])
        ->and($tools['open_bills'])->toBe(2);

    foreach ($questions as $question) {
        expect($question)->toHaveKeys(['id', 'question', 'expected_tool', 'expected_cents', 'reference_arguments'])
            ->and($question['question'])->toBeString()->not->toBe('')
            ->and($question['expected_cents'])->toBeInt()->toBeGreaterThan(0);
    }
});

it('finds the expected cents in the expected tool result', function (array $question) {
    $tool = match ($question['expected_tool']) {
        'sum_by_category' => new SumByCategory,
        'list_transactions' => new ListTransactions,
        'top_counterparties' => new TopCounterparties,
        'open_bills' => new OpenBills,
    };

    $result = $tool->handle($question['reference_arguments']);

    expect($result)->not->toHaveKey('error');
    $found = match ($question['expected_tool']) {
        'sum_by_category' => isset($question['reference_arguments']['category'])
            ? [$result['total_cents']]
            : [$result['money_in_cents'], $result['money_out_cents']],
        'list_transactions' => [max(array_column($result['transactions'], 'amount_cents'))],
        'top_counterparties' => [$result['counterparties'][0]['total_cents']],
        'open_bills' => [$result['total_cents']],
    };
    expect($found)->toContain($question['expected_cents']);
})->with(fn () => array_combine(array_column(evalQuestions(), 'id'), array_map(fn ($q) => [$q], evalQuestions())));

it('mixes open and paid bills, both directions, due before and after the eval today', function () {
    $bills = Bill::all();

    expect($bills->pluck('status')->unique()->sort()->values()->all())->toBe(['open', 'paid'])
        ->and($bills->pluck('direction')->unique()->sort()->values()->all())->toBe(['in', 'out'])
        ->and($bills->contains(fn ($bill) => $bill->due_on->toDateString() <= '2026-12-31'))->toBeTrue()
        ->and($bills->contains(fn ($bill) => $bill->due_on->toDateString() > '2026-12-31'))->toBeTrue();
});
