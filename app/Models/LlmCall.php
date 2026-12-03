<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Prism\Prism\Exceptions\PrismException;
use Throwable;

/**
 * One row per call to the LLM. Never the prompt, the answer or an exception message
 * (they may carry transaction text): only the hash of what was sent and the error class.
 */
class LlmCall extends Model
{
    public const PROVIDER = 'ollama';

    protected $fillable = [
        'provider', 'model', 'purpose', 'input_tokens', 'output_tokens',
        'latency_ms', 'success', 'error', 'prompt_hash',
    ];

    protected function casts(): array
    {
        return [
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'latency_ms' => 'integer',
            'success' => 'boolean',
        ];
    }

    /**
     * Never throws: a failed log must not break the categorization or the embedding.
     *
     * @param  int  $startedAt  hrtime(true) taken right before the call
     */
    public static function record(
        string $purpose,
        string $model,
        string $prompt,
        int $startedAt,
        ?int $inputTokens = null,
        ?int $outputTokens = null,
        ?Throwable $error = null,
    ): void {
        try {
            // Own transaction (a savepoint when nested), so a failed insert cannot abort the caller's transaction on Postgres.
            DB::transaction(fn () => static::create([
                'provider' => self::PROVIDER,
                'model' => $model,
                'purpose' => $purpose,
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'latency_ms' => intdiv(hrtime(true) - $startedAt, 1_000_000),
                'success' => $error === null,
                'error' => $error === null ? null : self::describe($error),
                'prompt_hash' => hash('sha256', $prompt),
            ]));
        } catch (Throwable $e) {
            Log::warning('Could not log the LLM call.', ['exception' => class_basename($e)]);
        }
    }

    /** Class short name plus the HTTP status when there is one; never the message. */
    private static function describe(Throwable $error): string
    {
        for ($e = $error; $e !== null; $e = $e->getPrevious()) {
            $status = match (true) {
                $e instanceof RequestException => $e->response->status(),
                $e instanceof PrismException => $e->httpStatus,
                default => null,
            };

            if ($status !== null) {
                return class_basename($error)." (HTTP $status)";
            }
        }

        return class_basename($error);
    }
}
