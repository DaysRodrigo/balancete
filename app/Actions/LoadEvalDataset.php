<?php

namespace App\Actions;

use App\Ai\Embedder;
use App\Jobs\ParseImport;
use App\Models\Bill;
use App\Models\Category;
use App\Models\Import;
use App\Models\Transaction;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use SplFileObject;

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

        // Counted from what this import owns, so a second run (same import) keeps the totals.
        $new = Transaction::where('import_id', $import->id)->count();
        $import->update([
            'rows_read' => count($rows),
            'rows_new' => $new,
            'rows_duplicated' => count($rows) - $new,
            'rows_failed' => 0,
        ]);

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

    public const BILL_COLUMNS = ['counterparty', 'amount_cents', 'due_on', 'direction', 'status'];

    /**
     * Loads the eval bills (counterparty;amount_cents;due_on;direction;status), our own fixture
     * in the columns of the model. Errors carry only the line number.
     *
     * @return int how many bills were created
     */
    public function bills(string $path): int
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException("Dataset file not found: {$path}");
        }

        $file = new SplFileObject($path);
        $file->setFlags(SplFileObject::READ_CSV | SplFileObject::READ_AHEAD | SplFileObject::SKIP_EMPTY | SplFileObject::DROP_NEW_LINE);
        $file->setCsvControl(';', '"', '');

        $bills = [];
        foreach ($file as $index => $row) {
            $line = $index + 1;
            if ($line === 1 || $row === [null] || $row === false) {
                continue;
            }

            $bill = count($row) === count(self::BILL_COLUMNS) ? array_combine(self::BILL_COLUMNS, array_map('trim', $row)) : [];
            $valid = $bill !== [] && Validator::make($bill, [
                'counterparty' => ['required', 'string', 'max:255'],
                'amount_cents' => ['required', 'regex:/^[1-9]\d{0,17}$/'],
                'due_on' => ['required', 'date_format:Y-m-d'],
                'direction' => ['required', 'in:in,out'],
                'status' => ['required', 'in:open,paid'],
            ])->passes();

            if (! $valid) {
                throw new RuntimeException("Invalid bill at line {$line} of {$path}.");
            }
            $bills[] = [...$bill, 'amount_cents' => (int) $bill['amount_cents']];
        }

        foreach ($bills as $bill) {
            Bill::create($bill);
        }

        return count($bills);
    }
}
