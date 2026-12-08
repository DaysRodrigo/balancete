<?php

namespace App\Actions;

use App\Jobs\ParseImport;
use App\Models\Import;
use Illuminate\Http\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Entry point for a bank statement upload (artisan command now, Filament in card #11).
 * An invalid file is rejected entirely: no import row, no stored file, no job.
 */
class ImportStatement
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    public const MAX_ACCOUNT_LENGTH = 100;

    /** Each row costs an embedding and an LLM call: bounds the work one upload can queue. */
    public const MAX_ROWS = 5000;

    public const REQUIRED_COLUMNS = ['data', 'descricao', 'valor'];

    private const SNIFF_BYTES = 8192;

    public function handle(string $path, string $account, ?string $originalName = null): Import
    {
        $account = trim($account);
        $fileName = mb_substr($originalName ?? basename($path), 0, 255);

        $this->validate($path, $account, $fileName);

        $import = DB::transaction(function () use ($path, $account, $fileName) {
            $import = Import::create([
                'file_name' => $fileName,
                'file_hash' => hash_file('sha256', $path),
                'account' => $account,
            ]);

            $stored = Storage::disk('local')->putFileAs('imports', new File($path), basename($import->storagePath()));
            if ($stored === false) {
                throw new RuntimeException("Could not store the file of import #{$import->id}.");
            }

            return $import;
        });

        ParseImport::dispatch($import);

        return $import;
    }

    private function validate(string $path, string $account, string $fileName): void
    {
        if ($account === '' || mb_strlen($account) > self::MAX_ACCOUNT_LENGTH || preg_match(ParseImport::CONTROL_CHARS, $account)) {
            $this->reject('account', __('Enter the account (up to :max characters).', ['max' => self::MAX_ACCOUNT_LENGTH]));
        }

        if (preg_match(ParseImport::CONTROL_CHARS, $fileName)) {
            $this->reject('file', __('The file name has invalid characters.'));
        }

        if (strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) !== 'csv') {
            $this->reject('file', __('The file must be a CSV (.csv).'));
        }

        if (! is_file($path) || ! is_readable($path)) {
            $this->reject('file', __('The file could not be read.'));
        }

        if (filesize($path) > self::MAX_BYTES) {
            $this->reject('file', __('The file may be at most 5 MB.'));
        }

        $head = (string) file_get_contents($path, length: self::SNIFF_BYTES);

        if (str_contains($head, "\0")) {
            $this->reject('file', __('The file must be text (CSV), not binary.'));
        }

        $header = rtrim(strtok($head, "\n") ?: '', "\r");
        $header = str_starts_with($header, "\xEF\xBB\xBF") ? substr($header, 3) : $header;

        if (! mb_check_encoding($header, 'UTF-8')) {
            $this->reject('file', __('The file must be in UTF-8.'));
        }

        $columns = array_map(fn (string $column) => strtolower(trim($column)), explode(';', $header));
        if (array_slice($columns, 0, 3) !== self::REQUIRED_COLUMNS) {
            $this->reject('file', __('The header must start with data;descricao;valor.'));
        }

        if ($this->countDataRows($path) > self::MAX_ROWS) {
            $this->reject('file', __('The file may have at most :max lines.', ['max' => self::MAX_ROWS]));
        }
    }

    /** Non-blank lines after the header, read as a stream (the file is at most 5 MB). */
    private function countDataRows(string $path): int
    {
        $handle = fopen($path, 'r');
        $count = -1;
        while (($line = fgets($handle)) !== false) {
            if (trim($line) !== '') {
                $count++;
            }
        }
        fclose($handle);

        return max($count, 0);
    }

    private function reject(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
