<?php

use App\Ai\Embedder;
use App\Models\Import;
use App\Models\Transaction;
use Database\Seeders\CategorySeeder;
use Tests\Fakes\FakeEmbedder;

beforeEach(function () {
    $this->seed(CategorySeeder::class);
    fakeEmbedder();
});

it('imports history.csv as user-labeled transactions with their category and embedding', function () {
    $this->artisan('balancete:seed-history')
        ->expectsOutputToContain('150 new')
        ->assertSuccessful();

    $rows = historyRows();
    $transactions = Transaction::with('category')->orderBy('id')->get();

    expect($transactions)->toHaveCount(150)
        ->and(Import::sole()->account)->toBe('Histórico (evals)');

    foreach ($transactions as $i => $transaction) {
        expect($transaction->category->name)->toBe($rows[$i]['categoria'])
            ->and($transaction->category_source)->toBe('user')
            ->and($transaction->confidence)->toBe('1.00')
            ->and($transaction->amount_cents)->toBe(abs($rows[$i]['cents']))
            ->and($transaction->embedding)->not->toBeNull();
    }
});

it('adds nothing when it runs twice', function () {
    $this->artisan('balancete:seed-history')->assertSuccessful();
    $updatedAt = Transaction::max('updated_at');

    $this->artisan('balancete:seed-history')
        ->expectsOutputToContain('0 new')
        ->assertSuccessful();

    expect(Transaction::count())->toBe(150)
        ->and(Import::count())->toBe(1)
        ->and(Transaction::max('updated_at'))->toBe($updatedAt);
});

it('embeds the description through the Embedder (which masks it), like the import pipeline', function () {
    $embedder = new class implements Embedder
    {
        public array $texts = [];

        public function embed(string $text): array
        {
            $this->texts[] = $text;

            return (new FakeEmbedder)->embed($text);
        }
    };
    app()->instance(Embedder::class, $embedder);

    $this->artisan('balancete:seed-history')->assertSuccessful();

    expect($embedder->texts)->toBe(array_column(historyRows(), 'descricao'));
});

it('completes the embeddings a failed run left behind', function () {
    $this->artisan('balancete:seed-history')->assertSuccessful();
    Transaction::query()->limit(3)->update(['embedding' => null]);

    $this->artisan('balancete:seed-history')->assertSuccessful();

    expect(Transaction::whereNull('embedding')->count())->toBe(0)
        ->and(Transaction::count())->toBe(150);
});

it('records the import totals, and keeps them on a second run', function () {
    $this->artisan('balancete:seed-history')->assertSuccessful();
    $this->artisan('balancete:seed-history')->assertSuccessful();

    expect(Import::sole()->only(['rows_read', 'rows_new', 'rows_duplicated', 'rows_failed']))->toBe([
        'rows_read' => 150,
        'rows_new' => 150,
        'rows_duplicated' => 0,
        'rows_failed' => 0,
    ]);
});
