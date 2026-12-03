<?php

namespace App\Ai;

interface Categorizer
{
    /**
     * @param  list<string>  $categories  allowed category names
     * @param  list<array{description: string, category: string}>  $examples  few-shot neighbors
     *
     * @throws InvalidAiResponse
     */
    public function categorize(string $description, array $categories, array $examples = []): Categorization;
}
