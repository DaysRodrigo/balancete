<?php

use App\Ai\Categorization;
use App\Ai\Categorizer;
use App\Jobs\CategorizeBatch;
use App\Models\Import;
use App\Models\Transaction;
use Database\Seeders\CategorySeeder;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    $this->seed(CategorySeeder::class);
    fakeEmbedder();
    $this->import = Import::create(['file_name' => 'extrato.csv', 'file_hash' => hash('sha256', 'batch'), 'account' => 'Banco Falso 0001']);
});

function batchTransaction(Import $import, string $description): Transaction
{
    return Transaction::create([
        'import_id' => $import->id,
        'occurred_on' => '2026-07-01',
        'description_raw' => $description,
        'description_normalized' => Transaction::normalizeDescription($description),
        'amount_cents' => 1000,
        'direction' => 'out',
        'fingerprint' => hash('sha256', $description),
    ]);
}

it('categorizes every transaction of the batch', function () {
    fakeCategorizer([new Categorization('Telecom', 0.9, 'a'), new Categorization('Energia', 0.9, 'b')]);
    $first = batchTransaction($this->import, 'PAG VIVO');
    $second = batchTransaction($this->import, 'PAG ENEL');

    (new CategorizeBatch([$first->id, $second->id]))->handle();

    expect($first->fresh()->category->name)->toBe('Telecom')
        ->and($second->fresh()->category->name)->toBe('Energia');
});

it('keeps going after one transaction fails and logs only its id', function () {
    Log::spy();
    $failing = batchTransaction($this->import, 'PIX JOAO DA SILVA CPF 123.456.789-00');
    $ok = batchTransaction($this->import, 'PAG ENEL');
    // Fails with an exception whose message quotes the description, as a driver error might.
    app()->instance(Categorizer::class, new class implements Categorizer
    {
        public function categorize(string $description, array $categories, array $examples = []): Categorization
        {
            if (str_contains($description, 'JOAO')) {
                throw new RuntimeException("Ollama down while reading {$description}");
            }

            return new Categorization('Energia', 0.9, 'bill');
        }
    });

    (new CategorizeBatch([$failing->id, $ok->id]))->handle();

    expect($ok->fresh()->category->name)->toBe('Energia')
        ->and($failing->fresh()->category_id)->toBeNull();

    Log::shouldHaveReceived('error')->once()->withArgs(function (string $message, array $context = []) use ($failing) {
        $logged = $message.json_encode($context);

        return str_contains($logged, (string) $failing->id)
            && ! str_contains($logged, 'JOAO')
            && ! str_contains($logged, '123.456');
    });
});

it('skips ids that no longer exist', function () {
    $categorizer = fakeCategorizer([new Categorization('Energia', 0.9, 'b')]);
    $ok = batchTransaction($this->import, 'PAG ENEL');

    (new CategorizeBatch([999999, $ok->id]))->handle();

    expect($categorizer->calls)->toHaveCount(1)
        ->and($ok->fresh()->category->name)->toBe('Energia');
});

it('runs once on the llm queue, in batches of 10, with the timeout below the redis retry_after', function () {
    $job = new CategorizeBatch([1]);

    expect($job->tries)->toBe(1)
        ->and($job->queue)->toBe('llm')
        ->and(CategorizeBatch::SIZE)->toBe(10)
        ->and($job->timeout)->toBeGreaterThanOrEqual(CategorizeBatch::SIZE * 10)
        ->and($job->timeout)->toBeLessThan(config('queue.connections.redis.retry_after'));
});
