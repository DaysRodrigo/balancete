<?php

namespace Tests\Fakes;

use App\Ai\Categorization;
use App\Ai\Categorizer;
use LogicException;
use Throwable;

/** Returns (or throws) the programmed answers in order and records every call. */
class FakeCategorizer implements Categorizer
{
    /** @var list<array{description: string, categories: list<string>, examples: array}> */
    public array $calls = [];

    /** @param  list<Categorization|Throwable>  $responses */
    public function __construct(private array $responses = []) {}

    public function categorize(string $description, array $categories, array $examples = []): Categorization
    {
        $this->calls[] = ['description' => $description, 'categories' => $categories, 'examples' => $examples];

        $response = array_shift($this->responses)
            ?? throw new LogicException('FakeCategorizer has no programmed answer left.');

        return $response instanceof Throwable ? throw $response : $response;
    }
}
