<?php

namespace Tests\Fakes;

use App\Ai\Categorization;
use App\Ai\Categorizer;
use LogicException;

/** Returns the programmed answers in order and records every call. */
class FakeCategorizer implements Categorizer
{
    /** @var list<array{description: string, categories: list<string>, examples: array}> */
    public array $calls = [];

    /** @param  list<Categorization>  $responses */
    public function __construct(private array $responses = []) {}

    public function categorize(string $description, array $categories, array $examples = []): Categorization
    {
        $this->calls[] = ['description' => $description, 'categories' => $categories, 'examples' => $examples];

        return array_shift($this->responses)
            ?? throw new LogicException('FakeCategorizer has no programmed answer left.');
    }
}
