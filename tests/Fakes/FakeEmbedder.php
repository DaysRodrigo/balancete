<?php

namespace Tests\Fakes;

use App\Ai\Embedder;

/** Same text, same unit vector: lets similarity tests run without Ollama. */
class FakeEmbedder implements Embedder
{
    public function embed(string $text): array
    {
        $vector = [];
        for ($i = 0; count($vector) < self::DIMENSIONS; $i++) {
            foreach (unpack('n*', hash('sha256', "$i|$text", true)) as $word) {
                $vector[] = $word / 32767.5 - 1.0;
            }
        }
        $vector = array_slice($vector, 0, self::DIMENSIONS);

        $norm = sqrt(array_sum(array_map(fn (float $x) => $x * $x, $vector)));

        return array_map(fn (float $x) => $x / $norm, $vector);
    }
}
