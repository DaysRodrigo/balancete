<?php

namespace App\Ai;

use App\Models\LlmCall;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Facades\Prism;
use Throwable;

class PrismEmbedder implements Embedder
{
    public function __construct(private SensitiveDataMasker $masker) {}

    public function embed(string $text): array
    {
        $model = config('services.ollama.embed_model');
        $input = $this->masker->mask($text);
        $startedAt = hrtime(true);
        $response = null;
        $error = null;

        try {
            $response = Prism::embeddings()
                ->using(Provider::Ollama, $model, ['url' => config('services.ollama.url')])
                ->withClientOptions(['timeout' => config('services.ollama.timeout')])
                ->fromInput($input)
                ->asEmbeddings();

            $vector = $response->embeddings[0]->embedding ?? [];

            if (count($vector) !== self::DIMENSIONS) {
                throw new InvalidAiResponse(sprintf('Expected %d dimensions, got %d.', self::DIMENSIONS, count($vector)));
            }

            return array_map(floatval(...), $vector);
        } catch (Throwable $e) {
            throw $error = $e;
        } finally {
            LlmCall::record('embed', $model, $input, $startedAt, $response?->usage->tokens, null, $error);
        }
    }
}
