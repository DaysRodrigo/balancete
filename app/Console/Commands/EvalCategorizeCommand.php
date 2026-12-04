<?php

namespace App\Console\Commands;

use App\Actions\CategorizeTransaction;
use App\Actions\LoadEvalDataset;
use App\Models\LlmCall;
use App\Models\Transaction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

/**
 * Measures layer 2 of the categorization (neighbors + LLM, no rules) on the labeled dataset.
 *
 * Everything runs inside one database transaction that is always rolled back: history.csv
 * goes in as "user" labels with embeddings (the few-shot memory), test.csv is categorized
 * row by row by the real CategorizeTransaction code, and the metrics are read before the
 * rollback, llm_calls included. Labeled rows already in the database are left out of the
 * neighbor search for the run, so the result depends on the dataset only.
 *
 * Only metrics, line numbers and category names reach the results file, never a description.
 */
class EvalCategorizeCommand extends Command
{
    public const HISTORY_ACCOUNT = 'Eval (history)';

    public const TEST_ACCOUNT = 'Eval (test)';

    public const UNCATEGORIZED = 'Sem categoria';

    public const TOP_CONFUSIONS = 5;

    protected $signature = 'eval:categorize
        {--model= : Chat model for this run only (default: services.ollama.chat_model)}
        {--fewshot=on : on = nearest labeled examples go to the LLM; off = no examples}
        {--dataset= : Directory with history.csv and test.csv (default: evals/dataset)}
        {--results= : Directory of the daily results file (default: evals/results)}';

    protected $description = 'Measure the LLM categorization (layer 2) on the eval dataset, without keeping any data';

    public function handle(LoadEvalDataset $load): int
    {
        $fewshot = $this->option('fewshot');
        $model = trim((string) ($this->option('model') ?? config('services.ollama.chat_model')));
        $dataset = rtrim((string) ($this->option('dataset') ?? base_path('evals/dataset')), '/');

        if (! in_array($fewshot, ['on', 'off'], true)) {
            return $this->abort('--fewshot must be "on" or "off".');
        }
        if ($model === '') {
            return $this->abort('--model cannot be empty.');
        }
        foreach (['history.csv', 'test.csv'] as $file) {
            if (! is_file("$dataset/$file")) {
                return $this->abort("Missing $dataset/$file.");
            }
        }

        config(['services.ollama.chat_model' => $model]);

        DB::beginTransaction();
        try {
            $run = $this->measure($load, $dataset, $fewshot === 'on');
        } catch (Throwable $e) {
            // Our own messages carry only a line number; anything else may quote row values.
            return $this->abort('Eval failed: '.($e::class === RuntimeException::class ? $e->getMessage() : class_basename($e)));
        } finally {
            DB::rollBack();
        }

        $run = ['ran_at' => now()->toIso8601String(), 'model' => $model, 'fewshot' => $fewshot === 'on', ...$run];
        $this->report($run);
        $file = $this->append($run);
        $this->info("Run appended to $file (database untouched).");

        return self::SUCCESS;
    }

    /** @return array<string, mixed> the metrics of one run */
    private function measure(LoadEvalDataset $load, string $dataset, bool $withExamples): array
    {
        $hidden = Transaction::whereIn('category_source', ['user', 'rule'])->update(['category_source' => null]);
        if ($hidden > 0) {
            $this->line("$hidden labeled transactions already in the database left out of the neighbor search.");
        }

        $history = $load->handle("$dataset/history.csv", self::HISTORY_ACCOUNT, asHistory: true);
        $test = $load->handle("$dataset/test.csv", self::TEST_ACCOUNT, asHistory: false);
        $lastCallBefore = LlmCall::max('id') ?? 0;
        $categorize = app(CategorizeTransaction::class);

        $this->withProgressBar($test, function (array $row) use ($categorize, $withExamples) {
            try {
                // A savepoint: a failed row cannot abort the run's transaction.
                DB::transaction(fn () => $categorize->categorizeWithLlm($row['transaction'], $withExamples));
            } catch (Throwable) {
                // Like CategorizeBatch: the row stays uncategorized and counts as wrong.
            }
        });
        $this->newLine(2);

        $ids = array_map(fn (array $row) => $row['transaction']->id, $test);
        $stored = Transaction::with('category:id,name')->whereKey($ids)->get()->keyBy('id');
        $inReview = Transaction::whereKey($ids)->needsReview()->pluck('id')->flip();

        $rows = array_map(function (array $row) use ($stored, $inReview) {
            $transaction = $stored[$row['transaction']->id];

            return [
                'row' => $row['line'],
                'expected' => $row['category'],
                'got' => $transaction->category->name ?? self::UNCATEGORIZED,
                'confidence' => $transaction->category_id === null ? null : (float) $transaction->confidence,
                'review' => $inReview->has($transaction->id),
            ];
        }, $test);

        return [
            'review_threshold' => (float) config('balancete.review_threshold'),
            'history_count' => count($history),
            'test_count' => count($rows),
            ...$this->accuracy($rows, ''),
            'per_category' => $this->perCategory($rows),
            'top_confusions' => $this->confusions($rows),
            'review' => [
                ...$this->accuracy(array_filter($rows, fn (array $row) => $row['review']), ''),
                ...$this->accuracy(array_filter($rows, fn (array $row) => ! $row['review']), 'auto_'),
            ],
            'llm' => $this->llmUsage($lastCallBefore, count($rows)),
            'errors' => array_values(array_map(
                fn (array $row) => array_diff_key($row, ['review' => true]),
                array_filter($rows, fn (array $row) => $row['got'] !== $row['expected']),
            )),
        ];
    }

    /** @return array<string, int|float|null> count, correct and accuracy, keys prefixed */
    private function accuracy(array $rows, string $prefix): array
    {
        $count = count($rows);
        $correct = count(array_filter($rows, fn (array $row) => $row['got'] === $row['expected']));

        return [
            "{$prefix}count" => $count,
            "{$prefix}correct" => $correct,
            "{$prefix}accuracy" => $count === 0 ? null : round($correct / $count, 4),
        ];
    }

    /** @return list<array{category: string, count: int, correct: int, accuracy: float}> by name */
    private function perCategory(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $groups[$row['expected']][] = $row;
        }
        ksort($groups, SORT_STRING);

        return array_map(
            fn (string $category, array $group) => ['category' => $category, ...$this->accuracy($group, '')],
            array_keys($groups),
            $groups,
        );
    }

    /** @return list<array{expected: string, got: string, count: int}> most frequent first, ties by name */
    private function confusions(array $rows): array
    {
        $counts = [];
        foreach ($rows as $row) {
            if ($row['got'] !== $row['expected']) {
                $key = $row['expected']."\0".$row['got'];
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }

        $confusions = array_map(function (string $key, int $count) {
            [$expected, $got] = explode("\0", $key);

            return ['expected' => $expected, 'got' => $got, 'count' => $count];
        }, array_keys($counts), $counts);

        usort($confusions, fn (array $a, array $b) => [$b['count'], $a['expected'], $a['got']] <=> [$a['count'], $b['expected'], $b['got']]);

        return array_slice($confusions, 0, self::TOP_CONFUSIONS);
    }

    /** The categorize calls of the run (retries included); embeddings are the same in both modes and stay out. */
    private function llmUsage(int $lastCallBefore, int $transactions): array
    {
        $calls = LlmCall::where('id', '>', $lastCallBefore)->where('purpose', 'categorize')->get();
        $prompt = (int) $calls->sum('input_tokens');
        $completion = (int) $calls->sum('output_tokens');

        return [
            'calls' => $calls->count(),
            'failed_calls' => $calls->where('success', false)->count(),
            'prompt_tokens' => $prompt,
            'completion_tokens' => $completion,
            'total_tokens' => $prompt + $completion,
            'mean_tokens_per_transaction' => $transactions === 0 ? null : round(($prompt + $completion) / $transactions, 1),
            'mean_latency_ms_per_transaction' => $transactions === 0 ? null : intdiv((int) $calls->sum('latency_ms'), $transactions),
        ];
    }

    private function report(array $run): void
    {
        $llm = $run['llm'];
        $this->table(['Metric', 'Value'], [
            ['Model', $run['model']],
            ['Few-shot', $run['fewshot'] ? 'on' : 'off'],
            ['History / test rows', "{$run['history_count']} / {$run['test_count']}"],
            ['Accuracy', $this->percent($run)],
            ['Review queue (threshold '.$run['review_threshold'].')', "{$run['review']['count']} rows, accuracy ".$this->percent($run['review'])],
            ['Auto-accepted', "{$run['review']['auto_count']} rows, accuracy ".$this->percent($run['review'], 'auto_')],
            ['LLM calls (failed)', "{$llm['calls']} ({$llm['failed_calls']})"],
            ['Tokens prompt + completion', "{$llm['prompt_tokens']} + {$llm['completion_tokens']} = {$llm['total_tokens']} (mean {$llm['mean_tokens_per_transaction']}/row)"],
            ['Mean LLM latency per row', "{$llm['mean_latency_ms_per_transaction']} ms"],
        ]);

        $this->table(['Expected category', 'Accuracy'], array_map(
            fn (array $category) => [$category['category'], $this->percent($category)],
            $run['per_category'],
        ));

        $this->table(['Top confusions (expected → got)', 'Count'], array_map(
            fn (array $confusion) => ["{$confusion['expected']} → {$confusion['got']}", $confusion['count']],
            $run['top_confusions'],
        ));
    }

    private function percent(array $metrics, string $prefix = ''): string
    {
        if ($metrics["{$prefix}accuracy"] === null) {
            return '-';
        }

        return sprintf('%.1f%% (%d/%d)', $metrics["{$prefix}correct"] / $metrics["{$prefix}count"] * 100, $metrics["{$prefix}correct"], $metrics["{$prefix}count"]);
    }

    private function abort(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }

    /** The day's file is a list of runs; each run appends one item. */
    private function append(array $run): string
    {
        $directory = rtrim((string) ($this->option('results') ?? base_path('evals/results')), '/');
        $file = $directory.'/'.now()->format('Y-m-d').'.json';
        File::ensureDirectoryExists($directory);

        $runs = is_file($file) ? json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) : [];
        $runs[] = $run;
        file_put_contents($file, json_encode($runs, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");

        return $file;
    }
}
