<?php

namespace App\Ai;

use Prism\Prism\Enums\Provider;
use Prism\Prism\Facades\Prism;

class PrismEmbedder implements Embedder
{
    public function __construct(private SensitiveDataMasker $masker) {}

    public function embed(string $text): array
    {
        $response = Prism::embeddings()
            ->using(Provider::Ollama, config('services.ollama.embed_model'), ['url' => config('services.ollama.url')])
            ->withClientOptions(['timeout' => config('services.ollama.timeout')])
            ->fromInput($this->masker->mask($text))
            ->asEmbeddings();

        $vector = $response->embeddings[0]->embedding ?? [];

        if (count($vector) !== self::DIMENSIONS) {
            throw new InvalidAiResponse(sprintf('Expected %d dimensions, got %d.', self::DIMENSIONS, count($vector)));
        }

        return array_map(floatval(...), $vector);
    }
}
