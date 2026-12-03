<?php

namespace App\Jobs;

use App\Actions\CategorizeTransaction;
use App\Models\Transaction;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Categorizes a small batch of transactions, one at a time: a failure on one
 * (Ollama down, timeout) is logged and the batch moves on. The failed one stays
 * uncategorized, so it shows up in the review queue.
 */
class CategorizeBatch implements ShouldQueue
{
    use Queueable;

    public const SIZE = 10;

    /** No automatic retry: it would pay again for the LLM calls that already succeeded. */
    public int $tries = 1;

    /** ~10 transactions x (embedding + up to 2 LLM calls); must stay below the redis retry_after. */
    public int $timeout = 300;

    /** @param list<int> $transactionIds */
    public function __construct(public array $transactionIds)
    {
        // Its own queue, so slow LLM work never holds up the imports on "default".
        $this->onQueue('llm');
    }

    public function handle(): void
    {
        $categorize = app(CategorizeTransaction::class);

        foreach (Transaction::whereKey($this->transactionIds)->orderBy('id')->get() as $transaction) {
            try {
                $categorize->handle($transaction);
            } catch (Throwable $e) {
                // Only ids and the exception class: messages may quote the description (personal data).
                Log::error('Categorization failed', [
                    'transaction_id' => $transaction->id,
                    'exception' => $e::class,
                ]);
            }
        }
    }
}
