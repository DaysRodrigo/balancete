<?php

namespace App\Ai;

final readonly class Categorization
{
    public function __construct(
        public string $category,
        public float $confidence,
        public string $reason,
    ) {}
}
