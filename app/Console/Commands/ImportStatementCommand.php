<?php

namespace App\Console\Commands;

use App\Actions\ImportStatement;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class ImportStatementCommand extends Command
{
    protected $signature = 'import:statement
        {file : Path to the CSV statement (data;descricao;valor)}
        {--account= : Bank account the statement belongs to}';

    protected $description = 'Validate a CSV bank statement and queue it for import';

    public function handle(ImportStatement $importStatement): int
    {
        try {
            $import = $importStatement->handle($this->argument('file'), (string) $this->option('account'));
        } catch (ValidationException $e) {
            foreach ($e->errors() as $messages) {
                foreach ($messages as $message) {
                    $this->error($message);
                }
            }

            return self::FAILURE;
        }

        $this->info("Import #{$import->id} queued.");

        return self::SUCCESS;
    }
}
