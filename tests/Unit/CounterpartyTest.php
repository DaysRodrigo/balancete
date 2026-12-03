<?php

use App\Models\Transaction;
use App\Tools\TopCounterparties;

function counterpartyOf(string $description): string
{
    return TopCounterparties::counterpartyOf(Transaction::normalizeDescription($description));
}

it('extracts the counterparty from a statement description', function (string $description, string $expected) {
    expect(counterpartyOf($description))->toBe($expected);
})->with([
    ['PAG BOLETO ENEL', 'enel'],
    ['PAG BOLETO CEMIG', 'cemig'],
    ['PIX RECEBIDO 803.802.851-18 ELAINE SERNA', 'elaine serna'],
    ['PIX RECEBIDO 80380285118 ELAINE SERNA', 'elaine serna'],
    ['PIX RECEBIDO 07.389.136/0001-84 SOARES COMERCIO LTDA', 'soares comercio ltda'],
    ['PIX ENVIADO [CPF] RAISSA PACHECO', 'raissa pacheco'],
    ['PIX RECEBIDO KAMILA GARCIA', 'kamila garcia'],
    ['DEBITO AUTOMATICO VIVO FIBRA', 'vivo fibra'],
    ['TED RECEBIDA SAITO DISTRIBUIDORA', 'saito distribuidora'],
    ['TED ENVIADA TORRES DISTRIBUIDORA', 'torres distribuidora'],
    ['TED ALUGUEL SALA COMERCIAL', 'aluguel sala comercial'],
    ['COMPRA CARTAO AMAZON', 'amazon'],
    ['PAG DAS SIMPLES NACIONAL', 'das simples nacional'],
    ['ESTORNO PIX GABRIELLE FRANCO', 'gabrielle franco'],
    ['TARIFA PACOTE SERVICOS', 'tarifa pacote servicos'],
    ['UBER *TRIP', 'uber *trip'],
    ['  pix   recebido   ana  saito ', 'ana saito'],
]);

it('keeps the description when stripping would leave nothing', function () {
    expect(counterpartyOf('PAG BOLETO'))->toBe('pag boleto')
        ->and(counterpartyOf('PIX RECEBIDO 803.802.851-18'))->toBe('pix recebido');
});

it('does not strip a prefix that is only the start of a word', function () {
    expect(counterpartyOf('PAGUE MENOS'))->toBe('pague menos');
});
