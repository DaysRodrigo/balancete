<?php

namespace App\Console\Commands;

use App\Ai\AskQuestion;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Throwable;

/** The chat without the panel: for the smoke test and the demo. */
class AskCommand extends Command
{
    protected $signature = 'balancete:ask {question : Question about the transactions, up to 500 characters}';

    protected $description = 'Ask a question answered through the 4 query tools, with the cited transaction ids';

    public function handle(AskQuestion $askQuestion): int
    {
        try {
            $answer = $askQuestion->ask((string) $this->argument('question'));
        } catch (ValidationException $e) {
            foreach ($e->validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        } catch (Throwable $e) {
            // Class only: the message of a provider error may echo the prompt.
            $this->error('Could not answer: '.class_basename($e));

            return self::FAILURE;
        }

        $this->line('Answer: '.$answer->text);

        if ($answer->toolCalls === []) {
            $this->line('Tools: none');
        } else {
            $this->line('Tools:');
            foreach ($answer->toolCalls as $call) {
                $status = isset($call['result']['error']) ? 'error: '.$call['result']['error'] : 'ok';
                $this->line('  - '.$call['name'].' '.json_encode((object) $call['arguments'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)." -> $status");
            }
        }

        $this->line('Transaction ids: '.($answer->transactionIds === [] ? 'none' : implode(', ', $answer->transactionIds)));

        if (! $answer->hasSource()) {
            $this->warn('No source: no tool returned data.');
        }

        if ($answer->unverifiedAmounts() !== []) {
            $this->warn('Amount not in source: '.implode(', ', $answer->unverifiedAmounts()));
        }

        return self::SUCCESS;
    }
}
