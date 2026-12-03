<?php

use App\Ai\InvalidAiResponse;
use App\Ai\PrismEmbedder;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\EmbeddingsResponseFake;
use Prism\Prism\ValueObjects\Embedding;

function embeddingsFake(array $vector): EmbeddingsResponseFake
{
    return EmbeddingsResponseFake::make()->withEmbeddings([Embedding::fromArray($vector)]);
}

it('returns the vector from the embeddings response', function () {
    $vector = array_fill(0, 768, 0.5);
    Prism::fake([embeddingsFake($vector)]);

    expect(app(PrismEmbedder::class)->embed('PAG BOLETO ENEL'))->toBe($vector);
});

it('sends the text to the configured embedding model on ollama', function () {
    config(['services.ollama.embed_model' => 'nomic-embed-text', 'services.ollama.url' => 'http://ollama:11434']);
    $fake = Prism::fake([embeddingsFake(array_fill(0, 768, 0.1))]);

    app(PrismEmbedder::class)->embed('PAG BOLETO ENEL');

    $fake->assertProviderConfig(['url' => 'http://ollama:11434']);
    $fake->assertRequest(function (array $requests) {
        expect($requests[0]->provider())->toBe('ollama')
            ->and($requests[0]->model())->toBe('nomic-embed-text')
            ->and($requests[0]->inputs())->toBe(['PAG BOLETO ENEL']);
    });
});

it('throws InvalidAiResponse when the vector does not have 768 dimensions', function (array $embeddings) {
    Prism::fake([EmbeddingsResponseFake::make()->withEmbeddings($embeddings)]);

    app(PrismEmbedder::class)->embed('PAG BOLETO ENEL');
})->throws(InvalidAiResponse::class)->with([
    'no embedding' => [[]],
    'wrong size' => [[Embedding::fromArray(array_fill(0, 384, 0.1))]],
]);

it('masks CPF, CNPJ and account numbers before embedding', function () {
    $fake = Prism::fake([embeddingsFake(array_fill(0, 768, 0.1))]);

    app(PrismEmbedder::class)->embed('PIX 803.802.851-18 07389136000184 AG 1234 CC 12345-6');

    $fake->assertRequest(fn (array $requests) => expect($requests[0]->inputs())
        ->toBe(['PIX [CPF] [CNPJ] AG [AGENCIA] CC [CONTA]']));
});
