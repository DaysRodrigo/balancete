<?php

namespace App\Console\Commands;

use App\Actions\LoadEvalDataset;
use App\Models\Transaction;
use Illuminate\Console\Command;

class SeedHistoryCommand extends Command
{
    public const ACCOUNT = 'Histórico (evals)';

    protected $signature = 'balancete:seed-history';

    protected $description = 'Load evals/dataset/history.csv into the database as user-labeled transactions (the initial memory for few-shot)';

    public function handle(LoadEvalDataset $load): int
    {
        $before = Transaction::count();
        $loaded = $load->handle(base_path('evals/dataset/history.csv'), self::ACCOUNT, asHistory: true);
        $new = Transaction::count() - $before;

        $this->info(sprintf('%d rows in history.csv, %d new, account "%s".', count($loaded), $new, self::ACCOUNT));

        return self::SUCCESS;
    }
}
