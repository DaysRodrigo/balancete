<?php

namespace App\Actions;

use App\Models\Bill;
use App\Models\Reconciliation;
use App\Models\Transaction;
use App\Tools\TopCounterparties;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Deterministic bill reconciliation, no LLM.
 *
 * A candidate for an open bill is a transaction not yet reconciled, in the same direction
 * (a payable is paid by money out), with exactly the same cents, within 3 days of the due date.
 * The automatic run reconciles a bill only when exactly one candidate has a similar
 * counterparty, and only when no other bill claims that same transaction in the run.
 * Anything else stays open for the manual choice. There is no undo.
 */
class ReconcileBills
{
    public const DAYS_AROUND_DUE = 3;

    public const SIMILARITY_THRESHOLD = 0.6;

    /** Words that say nothing about who the counterparty is, beyond those under 3 letters. */
    private const IGNORED_WORDS = ['ltda', 'eireli'];

    /** @return int how many bills were reconciled */
    public function handle(): int
    {
        $matches = [];
        foreach (Bill::where('status', 'open')->orderBy('due_on')->orderBy('id')->get() as $bill) {
            $similar = $this->candidates($bill)
                ->map(fn (Transaction $t) => ['transaction' => $t, 'score' => self::similarity($bill->counterparty, $t->description_normalized)])
                ->filter(fn (array $c) => $c['score'] >= self::SIMILARITY_THRESHOLD);

            if ($similar->count() === 1) {
                $matches[] = ['bill' => $bill, ...$similar->first()];
            }
        }

        // A transaction claimed by two or more bills goes to none of them.
        $claims = array_count_values(array_map(fn (array $m) => $m['transaction']->id, $matches));
        $reconciled = 0;
        foreach ($matches as $match) {
            if ($claims[$match['transaction']->id] === 1
                && $this->reconcile($match['bill'], $match['transaction'], 'exact', $match['score']) !== null) {
                $reconciled++;
            }
        }

        return $reconciled;
    }

    /** @return Collection<int, Transaction> by date */
    public function candidates(Bill $bill): Collection
    {
        return Transaction::query()
            ->whereDoesntHave('reconciliation')
            ->where('direction', $bill->direction)
            ->where('amount_cents', $bill->amount_cents)
            ->whereBetween('occurred_on', [
                $bill->due_on->copy()->subDays(self::DAYS_AROUND_DUE)->toDateString(),
                $bill->due_on->copy()->addDays(self::DAYS_AROUND_DUE)->toDateString(),
            ])
            ->orderBy('occurred_on')->orderBy('id')
            ->get();
    }

    /** The user's choice among the candidates, similar or not. */
    public function manually(Bill $bill, int $transactionId): Reconciliation
    {
        return DB::transaction(function () use ($bill, $transactionId) {
            $bill = Bill::lockForUpdate()->findOrFail($bill->id);
            if ($bill->status !== 'open') {
                throw ValidationException::withMessages(['transaction_id' => __('This bill is already paid.')]);
            }

            $transaction = $this->candidates($bill)->firstWhere('id', $transactionId);
            if ($transaction === null) {
                throw ValidationException::withMessages(['transaction_id' => __('Pick one of the candidate transactions.')]);
            }

            return $this->reconcile($bill, $transaction, 'manual', 1.0)
                ?? throw ValidationException::withMessages(['transaction_id' => __('This bill is already paid.')]);
        });
    }

    /**
     * Share of the bill counterparty words found among the transaction counterparty words,
     * 0 to 1 with 2 decimals. Both sides go through counterpartyOf (accents, case, PIX/TED
     * prefixes, CPF/CNPJ out). Whole words only; words under 3 letters and company suffixes
     * do not count. Takes a raw or normalized description.
     */
    public static function similarity(string $billCounterparty, string $description): float
    {
        $billWords = self::words($billCounterparty);
        if ($billWords === []) {
            return 0.0;
        }

        $found = count(array_intersect($billWords, self::words($description)));

        return round($found / count($billWords), 2);
    }

    /** @return list<string> unique meaningful words */
    private static function words(string $text): array
    {
        $counterparty = TopCounterparties::counterpartyOf(Transaction::normalizeDescription($text));
        $counterparty = preg_replace('/\[(cpf|cnpj|agencia|conta)\]/', ' ', $counterparty);

        return array_values(array_unique(array_filter(
            preg_split('/[^a-z0-9]+/', $counterparty, flags: PREG_SPLIT_NO_EMPTY),
            fn (string $word) => strlen($word) >= 3 && ! in_array($word, self::IGNORED_WORDS, true),
        )));
    }

    /** Null when the bill was paid meanwhile (a manual choice during the run). */
    private function reconcile(Bill $bill, Transaction $transaction, string $method, float $score): ?Reconciliation
    {
        return DB::transaction(function () use ($bill, $transaction, $method, $score) {
            if (Bill::whereKey($bill->id)->where('status', 'open')->update(['status' => 'paid']) === 0) {
                return null;
            }

            return Reconciliation::create([
                'bill_id' => $bill->id,
                'transaction_id' => $transaction->id,
                'method' => $method,
                'score' => $score,
            ]);
        });
    }
}
