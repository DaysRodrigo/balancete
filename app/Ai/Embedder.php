<?php

namespace App\Ai;

interface Embedder
{
    /** Matches transactions.embedding vector(768). */
    public const DIMENSIONS = 768;

    /**
     * @return list<float>
     *
     * @throws InvalidAiResponse
     */
    public function embed(string $text): array;
}
