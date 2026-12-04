<?php

namespace App\Actions;

use App\Ai\Embedder;
use App\Jobs\ParseImport;
use App\Models\Category;
use App\Models\Import;
use App\Models\Transaction;
use RuntimeException;

/**
 * Loads an eval dataset (data;descricao;valor;categoria) through the import parser, under
 * one account, without the queue: the same fingerprints make it idempotent.
 *
 * As history, every row is labeled by "user" with its categoria and embedded the way the
 * import pipeline does (the Embedder masks the text). As test, rows go in unlabeled; the
 * categoria is only returned, for the eval to compare against. Without $embed, labeled rows
 * skip the embedding (an eval that never searches neighbors needs no Embedder call).
 */
class LoadEvalDataset
{
    public const REASON = 'Dataset (evals)';

    public function __construct(private Embedder $embedder) {}

    /** @return list<array{line: int, category: string, transaction: Transaction}> in file order */
    public function handle(string $path, string $account, bool $asHistory, bool $embed = true): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException("Dataset file not found: {$path}");
        }

        $import = Import::firstOrCreate(
            ['account' => $account, 'file_hash' => hash_file('sha256', $path)],
            ['file_name' => basename($path), 'status' => 'done'],
        );
        $categories = Category::pluck('id', 'name');
        $rows = [];

        foreach ((new ParseImport($import))->parse($path) as $line => [$columns, $transaction]) {
            $category = trim((string) ($columns[3] ?? ''));

            // Only the line number: the row content is not repeated anywhere.
            if ($transaction === null) {
                throw new RuntimeException("Invalid row at line {$line} of {$path}.");
            }
            if (! $categories->has($category)) {
                throw new RuntimeException("Unknown category at line {$line} of {$path}.");
            }

            $rows[$line] = ['category' => $category, 'insert' => $asHistory ? [
                ...$transaction,
                'category_id' => $categories[$category],
                'category_source' => 'user',
                'confidence' => 1,
                'reason' => self::REASON,
            ] : $transaction];
        }

        foreach (array_chunk(array_column($rows, 'insert'), ParseImport::BATCH_SIZE) as $batch) {
            Transaction::insertOrIgnore($batch);
        }

        $stored = Transaction::whereIn('fingerprint', array_column(array_column($rows, 'insert'), 'fingerprint'))
            ->get()
            ->keyBy('fingerprint');

        $loaded = [];
        foreach ($rows as $line => $row) {
            $transaction = $stored[$row['insert']['fingerprint']];

            // Also completes what an earlier run left without an embedding (Ollama down midway).
            if ($asHistory && $embed && $transaction->embedding === null) {
                $transaction->update(['embedding' => $this->embedder->embed($transaction->description_raw)]);
            }

            $loaded[] = ['line' => $line, 'category' => $row['category'], 'transaction' => $transaction];
        }

        return $loaded;
    }
}
