<?php

use App\Ai\Categorizer;
use App\Ai\Embedder;
use App\Ai\PrismCategorizer;
use App\Ai\PrismEmbedder;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;

it('binds the interfaces to the Prism implementations', function () {
    expect(app(Embedder::class))->toBeInstanceOf(PrismEmbedder::class)
        ->and(app(Categorizer::class))->toBeInstanceOf(PrismCategorizer::class);
});

it('fails any stray HTTP request', function () {
    Http::get('http://ollama:11434/api/tags');
})->throws(StrayRequestException::class);

it('blocks the real embedder from reaching ollama', function () {
    app(Embedder::class)->embed('PAG BOLETO ENEL');
})->throws(StrayRequestException::class);

it('blocks the real categorizer from reaching ollama', function () {
    app(Categorizer::class)->categorize('PAG BOLETO ENEL', ['Energia']);
})->throws(StrayRequestException::class);
