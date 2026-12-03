<?php

use App\Ai\Categorization;
use App\Ai\Categorizer;
use App\Ai\Embedder;
use App\Ai\InvalidAiResponse;
use Tests\Fakes\FakeCategorizer;
use Tests\Fakes\FakeEmbedder;

it('gives a deterministic, normalized 768-dim vector per text', function () {
    $embedder = new FakeEmbedder;

    $a = $embedder->embed('PAG BOLETO ENEL');

    expect($a)->toHaveCount(768)
        ->and($a)->each->toBeFloat()
        ->and($embedder->embed('PAG BOLETO ENEL'))->toBe($a)
        ->and((new FakeEmbedder)->embed('PAG BOLETO ENEL'))->toBe($a)
        ->and($embedder->embed('TARIFA PACOTE'))->not->toBe($a)
        ->and(sqrt(array_sum(array_map(fn ($x) => $x * $x, $a))))->toEqualWithDelta(1.0, 1e-9);
});

it('returns the programmed categorizations in order and records the calls', function () {
    $categorizer = new FakeCategorizer([
        new Categorization('Energia', 0.9, 'bill'),
        new Categorization('Aluguel', 0.4, 'rent?'),
    ]);

    $first = $categorizer->categorize('PAG BOLETO ENEL', ['Energia', 'Aluguel']);
    $second = $categorizer->categorize('TED ALUGUEL', ['Energia', 'Aluguel'], [['description' => 'X', 'category' => 'Aluguel']]);

    expect($first->category)->toBe('Energia')
        ->and($second->category)->toBe('Aluguel')
        ->and($categorizer->calls)->toBe([
            ['description' => 'PAG BOLETO ENEL', 'categories' => ['Energia', 'Aluguel'], 'examples' => []],
            ['description' => 'TED ALUGUEL', 'categories' => ['Energia', 'Aluguel'], 'examples' => [['description' => 'X', 'category' => 'Aluguel']]],
        ]);
});

it('fails loudly when the fake categorizer runs out of programmed answers', function () {
    (new FakeCategorizer)->categorize('PAG BOLETO ENEL', ['Energia']);
})->throws(LogicException::class);

it('swaps the container bindings with the fake helpers', function () {
    $embedder = fakeEmbedder();
    $categorizer = fakeCategorizer([new Categorization('Energia', 0.9, 'bill')]);

    expect(app(Embedder::class))->toBe($embedder)
        ->and(app(Categorizer::class))->toBe($categorizer);
});

it('throws a programmed exception from the fake categorizer', function () {
    (new FakeCategorizer([new InvalidAiResponse('no JSON')]))->categorize('X', ['Energia']);
})->throws(InvalidAiResponse::class, 'no JSON');
