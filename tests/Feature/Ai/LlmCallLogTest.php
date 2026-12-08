<?php

use App\Actions\CategorizeTransaction;
use App\Ai\Categorizer;
use App\Ai\InvalidAiResponse;
use App\Ai\PrismCategorizer;
use App\Ai\PrismEmbedder;
use App\Models\Import;
use App\Models\LlmCall;
use App\Models\Transaction;
use Database\Seeders\CategorySeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\EmbeddingsResponseFake;
use Prism\Prism\Testing\StructuredResponseFake;
use Prism\Prism\ValueObjects\Embedding;
use Prism\Prism\ValueObjects\EmbeddingsUsage;
use Prism\Prism\ValueObjects\Usage;

const LOG_DESCRIPTION = 'PIX ENVIADO JOAO FALSO CPF 123.456.789-00';

function validAnswer(int $in = 42, int $out = 7): StructuredResponseFake
{
    return StructuredResponseFake::make()
        ->withStructured(['category' => 'Energia', 'confidence' => 0.9, 'reason' => 'Electricity bill'])
        ->withUsage(new Usage($in, $out));
}

function vectorAnswer(int $tokens = 12): EmbeddingsResponseFake
{
    return EmbeddingsResponseFake::make()
        ->withEmbeddings([Embedding::fromArray(array_fill(0, 768, 0.1))])
        ->withUsage(new EmbeddingsUsage($tokens));
}

/** Every column of every logged row, as one string, to look for leaked text. */
function loggedText(): string
{
    return json_encode(DB::table('llm_calls')->get()->all(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

beforeEach(function () {
    config(['services.ollama.chat_model' => 'qwen2.5:3b', 'services.ollama.embed_model' => 'nomic-embed-text']);
});

it('logs a successful categorization with its tokens', function () {
    Prism::fake([validAnswer(42, 7)]);

    app(PrismCategorizer::class)->categorize(LOG_DESCRIPTION, ['Energia', 'Aluguel']);

    $call = LlmCall::sole();
    expect($call->provider)->toBe('ollama')
        ->and($call->model)->toBe('qwen2.5:3b')
        ->and($call->purpose)->toBe('categorize')
        ->and($call->input_tokens)->toBe(42)
        ->and($call->output_tokens)->toBe(7)
        ->and($call->latency_ms)->toBeGreaterThanOrEqual(0)
        ->and($call->success)->toBeTrue()
        ->and($call->error)->toBeNull()
        ->and($call->prompt_hash)->toMatch('/^[0-9a-f]{64}$/');
});

it('logs a successful embedding with its tokens', function () {
    Prism::fake([vectorAnswer(12)]);

    app(PrismEmbedder::class)->embed(LOG_DESCRIPTION);

    $call = LlmCall::sole();
    expect($call->provider)->toBe('ollama')
        ->and($call->model)->toBe('nomic-embed-text')
        ->and($call->purpose)->toBe('embed')
        ->and($call->input_tokens)->toBe(12)
        ->and($call->output_tokens)->toBeNull()
        ->and($call->success)->toBeTrue()
        ->and($call->error)->toBeNull()
        ->and($call->prompt_hash)->toBe(hash('sha256', 'PIX ENVIADO JOAO FALSO CPF [CPF]'));
});

it('hashes exactly the masked prompts sent to the model', function () {
    $fake = Prism::fake([validAnswer()]);

    app(PrismCategorizer::class)->categorize(LOG_DESCRIPTION, ['Energia']);

    $fake->assertRequest(function (array $requests) {
        $sent = $requests[0]->systemPrompts()[0]->content."\n\n".$requests[0]->prompt();

        expect(LlmCall::sole()->prompt_hash)->toBe(hash('sha256', $sent));
    });
});

it('gives the same prompt the same hash and a different prompt another', function () {
    Prism::fake([validAnswer(), validAnswer(), validAnswer()]);

    app(PrismCategorizer::class)->categorize('PAG BOLETO ENEL', ['Energia']);
    app(PrismCategorizer::class)->categorize('PAG BOLETO ENEL', ['Energia']);
    app(PrismCategorizer::class)->categorize('PAG BOLETO SABESP', ['Energia']);

    [$first, $second, $third] = LlmCall::orderBy('id')->pluck('prompt_hash')->all();
    expect($first)->toBe($second)->and($third)->not->toBe($first);
});

it('logs an invalid structured answer as a failure with the class name only', function () {
    Prism::fake([StructuredResponseFake::make()->withStructured(['category' => 'Energia'])]);

    expect(fn () => app(PrismCategorizer::class)->categorize(LOG_DESCRIPTION, ['Energia']))
        ->toThrow(InvalidAiResponse::class);

    $call = LlmCall::sole();
    expect($call->success)->toBeFalse()
        ->and($call->error)->toBe('InvalidAiResponse')
        ->and($call->purpose)->toBe('categorize');
});

it('logs an embedding with the wrong dimensions as a failure', function () {
    Prism::fake([EmbeddingsResponseFake::make()->withEmbeddings([Embedding::fromArray([0.1, 0.2])])]);

    expect(fn () => app(PrismEmbedder::class)->embed(LOG_DESCRIPTION))->toThrow(InvalidAiResponse::class);

    expect(LlmCall::sole())
        ->success->toBeFalse()
        ->error->toBe('InvalidAiResponse')
        ->purpose->toBe('embed');
});

it('logs an HTTP error from ollama with class and status, never the message', function (string $purpose, Closure $call) {
    Http::fake(['*' => Http::response(['error' => 'model failed on '.LOG_DESCRIPTION], 500)]);

    expect($call)->toThrow(PrismException::class);

    $row = LlmCall::sole();
    expect($row->purpose)->toBe($purpose)
        ->and($row->success)->toBeFalse()
        ->and($row->error)->toBe('PrismException (HTTP 500)')
        ->and($row->input_tokens)->toBeNull()
        ->and($row->output_tokens)->toBeNull();
})->with([
    'categorize' => ['categorize', fn () => app(PrismCategorizer::class)->categorize(LOG_DESCRIPTION, ['Energia'])],
    'embed' => ['embed', fn () => app(PrismEmbedder::class)->embed(LOG_DESCRIPTION)],
]);

it('stores neither the description, the CPF nor the prompt in any column', function () {
    Prism::fake([validAnswer(), vectorAnswer(), StructuredResponseFake::make()->withStructured([])]);

    app(PrismCategorizer::class)->categorize(LOG_DESCRIPTION, ['Energia'], [['description' => 'PAG BOLETO ENEL', 'category' => 'Energia']]);
    app(PrismEmbedder::class)->embed(LOG_DESCRIPTION);
    rescue(fn () => app(PrismCategorizer::class)->categorize(LOG_DESCRIPTION, ['Energia']), report: false);

    $text = loggedText();
    expect(LlmCall::count())->toBe(3)
        ->and($text)->not->toContain('JOAO')
        ->and($text)->not->toContain('123.456.789-00')
        ->and($text)->not->toContain('[CPF]')
        ->and($text)->not->toContain('ENEL')
        ->and($text)->not->toContain('untrusted');
});

it('logs both attempts when the action retries an invalid answer', function () {
    $this->seed(CategorySeeder::class);
    fakeEmbedder();
    app()->bind(Categorizer::class, PrismCategorizer::class);
    Prism::fake([StructuredResponseFake::make()->withStructured(['category' => 'Energia']), validAnswer()]);
    $import = Import::create(['file_name' => 'extrato.csv', 'file_hash' => bin2hex(random_bytes(32)), 'account' => 'Banco Falso 0001']);
    $transaction = Transaction::create([
        'import_id' => $import->id,
        'occurred_on' => '2026-07-01',
        'description_raw' => 'PAG BOLETO ENEL',
        'description_normalized' => Transaction::normalizeDescription('PAG BOLETO ENEL'),
        'amount_cents' => 12345,
        'direction' => 'out',
        'fingerprint' => bin2hex(random_bytes(32)),
    ]);

    app(CategorizeTransaction::class)->handle($transaction);

    expect(LlmCall::orderBy('id')->get(['purpose', 'success'])->toArray())->toBe([
        ['purpose' => 'categorize', 'success' => false],
        ['purpose' => 'categorize', 'success' => true],
    ])->and($transaction->refresh()->category->name)->toBe('Energia');
});

it('does not break the call when writing the log fails', function () {
    Schema::rename('llm_calls', 'llm_calls_gone');
    Log::spy();
    Prism::fake([validAnswer()]);

    $result = app(PrismCategorizer::class)->categorize('PAG BOLETO ENEL', ['Energia']);

    expect($result->category)->toBe('Energia')
        // The failed insert did not poison the surrounding (test) transaction.
        ->and(DB::table('llm_calls_gone')->count())->toBe(0);
    Log::shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message, array $context) => $message === 'Could not log the LLM call.'
            && $context === ['exception' => 'QueryException']
    );
});

it('rethrows the LLM error, not the logging error, when both fail', function () {
    Schema::rename('llm_calls', 'llm_calls_gone');
    Log::spy();
    Prism::fake([StructuredResponseFake::make()->withStructured([])]);

    expect(fn () => app(PrismCategorizer::class)->categorize('PAG BOLETO ENEL', ['Energia']))
        ->toThrow(InvalidAiResponse::class);
});
