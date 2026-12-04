<?php

namespace App\Console\Commands;

use App\Actions\LoadEvalDataset;
use App\Ai\Answer;
use App\Ai\AskQuestion;
use App\Models\Bill;
use App\Models\LlmCall;
use App\Models\Transaction;
use App\Support\Money;
use App\Tools\ListTransactions;
use App\Tools\OpenBills;
use App\Tools\SumByCategory;
use App\Tools\TopCounterparties;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

/**
 * Measures the chat (tool choice + cited value) on questions with one known numeric answer.
 *
 * Everything runs inside one database transaction that is always rolled back: every
 * transaction already in the database is deleted for the run, so the tools see only the
 * dataset (history.csv and test.csv, both labeled "user", no embeddings; bills.csv for
 * the bills, which replace the existing ones the same way), and the clock
 * is frozen on TODAY so relative periods ("este mês") have one meaning.
 *
 * Only ids, tool names, flags, cents and latencies reach the results file, never the
 * question or the answer text.
 */
class EvalQuestionsCommand extends Command
{
    public const HISTORY_ACCOUNT = 'Eval (history)';

    public const TEST_ACCOUNT = 'Eval (test)';

    public const TODAY = '2026-12-31 12:00:00';

    protected $signature = 'eval:questions
        {--model= : Chat model for this run only (default: services.ollama.chat_model)}
        {--dataset= : Directory with history.csv, test.csv and bills.csv (default: evals/dataset)}
        {--questions= : JSON file with the questions (default: evals/questions.json)}
        {--results= : Directory of the daily results file (default: evals/results)}';

    protected $description = 'Measure the chat answers (right tool, right value) on the eval questions, without keeping any data';

    public function handle(LoadEvalDataset $load): int
    {
        $model = trim((string) ($this->option('model') ?? config('services.ollama.chat_model')));
        $dataset = rtrim((string) ($this->option('dataset') ?? base_path('evals/dataset')), '/');

        if ($model === '') {
            return $this->abort('--model cannot be empty.');
        }
        foreach (['history.csv', 'test.csv', 'bills.csv'] as $file) {
            if (! is_file("$dataset/$file")) {
                return $this->abort("Missing $dataset/$file.");
            }
        }
        try {
            $questions = $this->questions((string) ($this->option('questions') ?? base_path('evals/questions.json')));
        } catch (RuntimeException $e) {
            return $this->abort($e->getMessage());
        }

        config(['services.ollama.chat_model' => $model]);
        $ranAt = now()->toIso8601String();
        $previousNow = Carbon::getTestNow();

        DB::beginTransaction();
        try {
            $run = $this->measure($load, $dataset, $questions);
        } catch (Throwable $e) {
            // Our own messages carry only a line number; anything else may quote row values.
            return $this->abort('Eval failed: '.($e::class === RuntimeException::class ? $e->getMessage() : class_basename($e)));
        } finally {
            Carbon::setTestNow($previousNow);
            DB::rollBack();
        }

        $run = ['eval' => 'questions', 'ran_at' => $ranAt, 'model' => $model, ...$run];
        $this->report($run);
        $file = $this->append($run);
        $this->info("Run appended to $file (database untouched).");

        return self::SUCCESS;
    }

    /**
     * Errors name the index only: a question text is never echoed.
     *
     * @return list<array{id: string, question: string, expected_tool: string, expected_cents: int}>
     */
    private function questions(string $file): array
    {
        if (! is_file($file) || ! is_readable($file)) {
            throw new RuntimeException("Missing questions file $file.");
        }

        $questions = json_decode(file_get_contents($file), true);
        if (! is_array($questions) || ! array_is_list($questions) || $questions === []) {
            throw new RuntimeException('The questions file must be a non-empty JSON list.');
        }

        $tools = [(new SumByCategory)->name(), (new ListTransactions)->name(), (new TopCounterparties)->name(), (new OpenBills)->name()];
        $ids = [];
        foreach ($questions as $index => $question) {
            $valid = is_array($question)
                && is_string($question['id'] ?? null) && trim($question['id']) !== '' && ! isset($ids[$question['id']])
                && is_string($question['question'] ?? null) && trim($question['question']) !== ''
                && in_array($question['expected_tool'] ?? null, $tools, true)
                && is_int($question['expected_cents'] ?? null) && $question['expected_cents'] > 0;

            if (! $valid) {
                throw new RuntimeException("Invalid question at index $index.");
            }
            $ids[$question['id']] = true;
        }

        return $questions;
    }

    /** @return array<string, mixed> the metrics of one run */
    private function measure(LoadEvalDataset $load, string $dataset, array $questions): array
    {
        // Deleted only inside the run's transaction: the rollback brings them back.
        DB::table('reconciliations')->delete();
        $hidden = Transaction::query()->delete();
        if ($hidden > 0) {
            $this->line("$hidden transactions already in the database left out of the run.");
        }
        $hiddenBills = Bill::query()->delete();
        if ($hiddenBills > 0) {
            $this->line("$hiddenBills bills already in the database left out of the run.");
        }

        $load->handle("$dataset/history.csv", self::HISTORY_ACCOUNT, asHistory: true, embed: false);
        $load->handle("$dataset/test.csv", self::TEST_ACCOUNT, asHistory: true, embed: false);
        // Loaded with their status as written, never reconciled: the open_bills answers stay fixed.
        $load->bills("$dataset/bills.csv");

        Carbon::setTestNow(Carbon::parse(self::TODAY));
        $lastCallBefore = LlmCall::max('id') ?? 0;
        $ask = app(AskQuestion::class);

        $rows = [];
        $this->withProgressBar($questions, function (array $question) use ($ask, &$rows) {
            $startedAt = hrtime(true);
            try {
                // A savepoint: a failed question cannot abort the run's transaction.
                $answer = DB::transaction(fn () => $ask->ask($question['question']));
                $rows[] = $this->score($question, $answer, intdiv(hrtime(true) - $startedAt, 1_000_000));
            } catch (Throwable $e) {
                $rows[] = ['id' => $question['id'], 'tool_ok' => false, 'value_ok' => false, 'error' => class_basename($e)];
            }
        });
        $this->newLine(2);

        $count = count($rows);
        $tool = count(array_filter($rows, fn (array $row) => $row['tool_ok']));
        $value = count(array_filter($rows, fn (array $row) => $row['value_ok']));
        $both = count(array_filter($rows, fn (array $row) => $row['tool_ok'] && $row['value_ok']));

        return [
            'today' => Carbon::parse(self::TODAY)->toDateString(),
            'question_count' => $count,
            'tool_correct' => $tool,
            'tool_accuracy' => round($tool / $count, 4),
            'value_correct' => $value,
            'value_accuracy' => round($value / $count, 4),
            'both_correct' => $both,
            'both_accuracy' => round($both / $count, 4),
            'llm' => $this->llmUsage($lastCallBefore, $count),
            'questions' => $rows,
        ];
    }

    /**
     * tool_ok: the expected tool ran and returned data (not an error).
     * value_ok: the expected cents are written in the answer and came from a tool result.
     *
     * @return array{id: string, tools: list<string>, tool_ok: bool, value_ok: bool, amounts_cents: list<int>, latency_ms: int}
     */
    private function score(array $question, Answer $answer, int $latencyMs): array
    {
        $toolOk = false;
        foreach ($answer->toolCalls as $call) {
            if ($call['name'] === $question['expected_tool'] && ! array_key_exists('error', $call['result'])) {
                $toolOk = true;
            }
        }

        $amounts = array_values(array_unique(array_filter(
            array_map(fn (string $written) => Money::brlToCents($written), Money::brlAmountsIn($answer->text)),
            fn (?int $cents) => $cents !== null,
        )));
        $unverified = array_map(fn (string $written) => Money::brlToCents($written), $answer->unverifiedAmounts());
        $expected = $question['expected_cents'];

        return [
            'id' => $question['id'],
            'tools' => array_column($answer->toolCalls, 'name'),
            'tool_ok' => $toolOk,
            'value_ok' => in_array($expected, $amounts, true) && ! in_array($expected, $unverified, true),
            'amounts_cents' => $amounts,
            'latency_ms' => $latencyMs,
        ];
    }

    /** The chat calls of the run (one per question that completed). */
    private function llmUsage(int $lastCallBefore, int $questions): array
    {
        $calls = LlmCall::where('id', '>', $lastCallBefore)->where('purpose', 'chat')->get();
        $prompt = (int) $calls->sum('input_tokens');
        $completion = (int) $calls->sum('output_tokens');

        return [
            'calls' => $calls->count(),
            'failed_calls' => $calls->where('success', false)->count(),
            'prompt_tokens' => $prompt,
            'completion_tokens' => $completion,
            'total_tokens' => $prompt + $completion,
            'mean_tokens_per_question' => round(($prompt + $completion) / $questions, 1),
            'mean_latency_ms_per_question' => intdiv((int) $calls->sum('latency_ms'), $questions),
        ];
    }

    private function report(array $run): void
    {
        $llm = $run['llm'];
        $this->table(['Metric', 'Value'], [
            ['Model', $run['model']],
            ['Questions (today = '.$run['today'].')', $run['question_count']],
            ['Right tool', $this->percent($run, 'tool')],
            ['Right value', $this->percent($run, 'value')],
            ['Both', $this->percent($run, 'both')],
            ['LLM calls (failed)', "{$llm['calls']} ({$llm['failed_calls']})"],
            ['Tokens prompt + completion', "{$llm['prompt_tokens']} + {$llm['completion_tokens']} = {$llm['total_tokens']} (mean {$llm['mean_tokens_per_question']}/question)"],
            ['Mean LLM latency per question', "{$llm['mean_latency_ms_per_question']} ms"],
        ]);

        $this->table(['Question', 'Tools called', 'Tool', 'Value'], array_map(fn (array $row) => [
            $row['id'],
            isset($row['error']) ? 'error: '.$row['error'] : (implode(', ', $row['tools']) ?: '-'),
            $row['tool_ok'] ? 'ok' : 'wrong',
            $row['value_ok'] ? 'ok' : 'wrong',
        ], $run['questions']));
    }

    private function percent(array $run, string $metric): string
    {
        return sprintf('%.1f%% (%d/%d)', $run["{$metric}_accuracy"] * 100, $run["{$metric}_correct"], $run['question_count']);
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
