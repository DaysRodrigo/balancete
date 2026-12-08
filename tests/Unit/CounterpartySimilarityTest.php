<?php

use App\Actions\ReconcileBills;

it('scores the share of the bill counterparty words found in the transaction counterparty', function (string $bill, string $description, float $expected) {
    expect(ReconcileBills::similarity($bill, $description))->toBe($expected);
})->with([
    'same name' => ['CEMIG', 'PAG BOLETO CEMIG', 1.0],
    'accents and case' => ['Energia Elétrica São João', 'PAG BOLETO ENERGIA ELETRICA SAO JOAO', 1.0],
    'transaction has more words' => ['VIVO', 'DEBITO AUTOMATICO VIVO FIBRA', 1.0],
    'PIX prefix and CPF' => ['Raissa Pacheco', 'PIX ENVIADO 803.802.851-19 RAISSA PACHECO', 1.0],
    'TED prefix and [CPF] mask' => ['Raissa Pacheco', 'TED ENVIADA [CPF] RAISSA PACHECO', 1.0],
    'CNPJ on both sides' => ['Soares Comercio 07.389.136/0001-85', 'PIX RECEBIDO 07.389.136/0001-85 SOARES COMERCIO', 1.0],
    'company suffix ignored' => ['Torres Distribuidora Ltda', 'TED ENVIADA TORRES DISTRIBUIDORA', 1.0],
    'short words ignored' => ['Maria da Silva', 'PIX ENVIADO MARIA SILVA', 1.0],
    'two of three words' => ['Alfa Comercio Alimentos', 'PAG BOLETO ALFA COMERCIO', 0.67],
    'half' => ['Maria Silva', 'PIX ENVIADO MARIA SOUZA', 0.5],
    'none' => ['CEMIG', 'PAG BOLETO ENEL', 0.0],
    'part of a word does not count' => ['VIVO', 'PAG BOLETO VIVOTECH', 0.0],
    'bill with no meaningful word' => ['SA', 'PAG BOLETO SA', 0.0],
    'bill that is only a document' => ['803.802.851-19', 'PIX ENVIADO 803.802.851-19 RAISSA', 0.0],
]);

it('treats 0.6 and above as similar', function () {
    expect(ReconcileBills::SIMILARITY_THRESHOLD)->toBe(0.6)
        ->and(ReconcileBills::similarity('Alfa Comercio Alimentos', 'PAG BOLETO ALFA COMERCIO'))->toBeGreaterThanOrEqual(ReconcileBills::SIMILARITY_THRESHOLD)
        ->and(ReconcileBills::similarity('Maria Silva', 'PIX ENVIADO MARIA SOUZA'))->toBeLessThan(ReconcileBills::SIMILARITY_THRESHOLD);
});
