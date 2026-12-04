<?php

namespace App\Jobs;

use App\Actions\ReconcileBills;
use App\Models\Import;
use App\Models\Transaction;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use SplFileObject;
use Throwable;

/**
 * Streams the stored CSV line by line and inserts the valid rows in batches,
 * all inside one database transaction: a failure leaves no partial import.
 *
 * Amounts: `amount_cents` is always positive and the sign lives in `direction`
 * (in/out). Parsing uses only string and integer math, never floats.
 *
 * Idempotency: the fingerprint is unique and made of the normalized account,
 * date, signed cents, normalized description and the occurrence of that same
 * combination within the file (#1, #2...). Two identical purchases on the same
 * day are kept, and re-importing the file yields the same fingerprints, which
 * ON CONFLICT DO NOTHING ignores and counts as duplicated.
 *
 * The CSV text is untrusted: it is only ever bound as a query parameter and
 * stored as data. Rows with control characters are rejected. Values starting
 * with "=", "+", "-" or "@" are kept as-is; any future spreadsheet export must
 * escape them. Errors never carry row content (it may hold personal data).
 *
 * After the commit, the new transactions go to CategorizeBatch in chunks and the open
 * bills are reconciled (ReconcileBills).
 */
class ParseImport implements ShouldQueue
{
    use Queueable;

    public const MAX_DESCRIPTION_LENGTH = 255;

    public const BATCH_SIZE = 500;

    public const CONTROL_CHARS = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/';

    /** 18 digits always fit in a PHP int and in a Postgres bigint. */
    private const MAX_AMOUNT_DIGITS = 18;

    public int $tries = 1;

    /** Must stay below the redis connection retry_after (config/queue.php). */
    public int $timeout = 300;

    /** @var array<string, int> occurrences of each base key within this file */
    private array $occurrences = [];

    public function __construct(public Import $import) {}

    public function handle(): void
    {
        $this->import->update(['status' => 'processing']);
        $counts = ['rows_read' => 0, 'rows_new' => 0, 'rows_duplicated' => 0, 'rows_failed' => 0];

        try {
            DB::transaction(function () use (&$counts) {
                $batch = [];
                foreach ($this->parse(Storage::disk('local')->path($this->import->storagePath())) as [, $transaction]) {
                    $counts['rows_read']++;

                    if ($transaction === null) {
                        $counts['rows_failed']++;

                        continue;
                    }

                    $batch[] = $transaction;
                    if (count($batch) === self::BATCH_SIZE) {
                        $this->insert($batch, $counts);
                        $batch = [];
                    }
                }
                $this->insert($batch, $counts);

                $this->import->update([...$counts, 'status' => 'done']);
            });
        } catch (Throwable) {
            // No "previous": driver messages can quote row values.
            throw new RuntimeException("Import #{$this->import->id} failed at row {$counts['rows_read']}");
        }

        try {
            $this->dispatchCategorization();
        } catch (Throwable $e) {
            // The rows are committed and the import is done; what was not dispatched shows up as uncategorized.
            Log::error('Categorization dispatch failed', ['import_id' => $this->import->id, 'exception' => $e::class]);
        }

        try {
            // Needs only amounts, dates and descriptions, not categories: it does not wait for the LLM.
            app(ReconcileBills::class)->handle();
        } catch (Throwable $e) {
            // The import stays done; "Conciliar agora" runs it again.
            Log::error('Reconciliation failed', ['import_id' => $this->import->id, 'exception' => $e::class]);
        }
    }

    /**
     * After the commit, so the workers can see the rows. Duplicates were ignored
     * and still belong to the earlier import, so this import's rows are the new ones.
     */
    private function dispatchCategorization(): void
    {
        Transaction::where('import_id', $this->import->id)
            ->orderBy('id')
            ->pluck('id')
            ->chunk(CategorizeBatch::SIZE)
            ->each(fn ($ids) => CategorizeBatch::dispatch($ids->values()->all()));
    }

    public function failed(?Throwable $exception): void
    {
        $this->import->update(['status' => 'failed']);
    }

    /**
     * Each data row keyed by its line in the file: the raw CSV columns and the transaction
     * row ready to insert, or null when the row is invalid. Inserts nothing; the evals
     * (eval:categorize, balancete:seed-history) reuse it to load the labeled dataset.
     *
     * @return iterable<int, array{0: array<int, string|null>, 1: array<string, mixed>|null}>
     */
    public function parse(string $path): iterable
    {
        foreach ($this->rows($path) as $line => $row) {
            yield $line => [$row, $this->parseRow($row)];
        }
    }

    /** @return iterable<int, array<int, string|null>> data rows by line number (1-based), header and blank lines skipped */
    private function rows(string $path): iterable
    {
        $file = new SplFileObject($path);
        $file->setFlags(SplFileObject::READ_CSV | SplFileObject::READ_AHEAD | SplFileObject::SKIP_EMPTY | SplFileObject::DROP_NEW_LINE);
        $file->setCsvControl(';', '"', '');

        $isHeader = true;
        foreach ($file as $row) {
            if ($isHeader) {
                $isHeader = false;

                continue;
            }
            if ($row !== [null] && $row !== false) {
                yield $file->key() + 1 => $row;
            }
        }
    }

    /** @param list<array<string, mixed>> $batch */
    private function insert(array $batch, array &$counts): void
    {
        if ($batch === []) {
            return;
        }

        $inserted = DB::table('transactions')->insertOrIgnore($batch);
        $counts['rows_new'] += $inserted;
        $counts['rows_duplicated'] += count($batch) - $inserted;
    }

    /** @return array<string, mixed>|null null when the row is invalid */
    private function parseRow(array $row): ?array
    {
        $line = implode(';', $row);
        if (count($row) < 3 || ! mb_check_encoding($line, 'UTF-8') || preg_match(self::CONTROL_CHARS, $line)) {
            return null;
        }

        $date = $this->parseDate((string) $row[0]);
        $signedCents = $this->parseCents((string) $row[2]);
        $description = trim((string) $row[1]);
        $normalized = Transaction::normalizeDescription($description);

        if ($date === null || $signedCents === null || $normalized === ''
            || mb_strlen($description) > self::MAX_DESCRIPTION_LENGTH) {
            return null;
        }

        $baseKey = implode('|', [Transaction::normalizeDescription($this->import->account), $date, $signedCents, $normalized]);
        $occurrence = $this->occurrences[$baseKey] = ($this->occurrences[$baseKey] ?? 0) + 1;
        $now = now();

        return [
            'import_id' => $this->import->id,
            'occurred_on' => $date,
            'description_raw' => $description,
            'description_normalized' => $normalized,
            'amount_cents' => abs($signedCents),
            'direction' => $signedCents < 0 ? 'out' : 'in',
            'fingerprint' => hash('sha256', "{$baseKey}|#{$occurrence}"),
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /** "dd/mm/aaaa" to "aaaa-mm-dd", rejecting impossible dates such as 31/02. */
    private function parseDate(string $value): ?string
    {
        if (! preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', trim($value), $m)
            || ! checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return null;
        }

        return "{$m[3]}-{$m[2]}-{$m[1]}";
    }

    /** "-1.234,56" to -123456. Zero is rejected: it is not a transaction. */
    private function parseCents(string $value): ?int
    {
        if (! preg_match('/^(-?)(\d{1,3}(?:\.\d{3})*|\d+),(\d{2})$/', trim($value), $m)) {
            return null;
        }

        $digits = ltrim(str_replace('.', '', $m[2]).$m[3], '0');
        if ($digits === '' || strlen($digits) > self::MAX_AMOUNT_DIGITS) {
            return null;
        }

        return $m[1] === '-' ? -(int) $digits : (int) $digits;
    }
}
