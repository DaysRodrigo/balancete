<?php

use App\Ai\SensitiveDataMasker;

function mask(string $text): string
{
    return (new SensitiveDataMasker)->mask($text);
}

it('masks a CPF with and without punctuation', function (string $text, string $expected) {
    expect(mask($text))->toBe($expected);
})->with([
    'formatted' => ['PIX RECEBIDO 803.802.851-19 ELAINE SERNA', 'PIX RECEBIDO [CPF] ELAINE SERNA'],
    'digits only' => ['PIX RECEBIDO 80380285119 ELAINE SERNA', 'PIX RECEBIDO [CPF] ELAINE SERNA'],
    'at the start' => ['803.802.851-19 PIX', '[CPF] PIX'],
    'glued to a dash' => ['PIX-80380285119', 'PIX-[CPF]'],
    'spaced' => ['PIX 803 802 851 19 ELAINE', 'PIX [CPF] ELAINE'],
    'slash before check digits' => ['PIX 803.802.851/19 ELAINE', 'PIX [CPF] ELAINE'],
    'space before check digits' => ['PIX 803.802.851 19 ELAINE', 'PIX [CPF] ELAINE'],
]);

it('masks a CNPJ with and without punctuation', function (string $text, string $expected) {
    expect(mask($text))->toBe($expected);
})->with([
    'formatted' => ['PIX RECEBIDO 07.389.136/0001-85 SOARES LTDA', 'PIX RECEBIDO [CNPJ] SOARES LTDA'],
    'digits only' => ['PIX RECEBIDO 07389136000185 SOARES LTDA', 'PIX RECEBIDO [CNPJ] SOARES LTDA'],
    'at the end' => ['TED ENVIADA 75.845.089/0001-97', 'TED ENVIADA [CNPJ]'],
    'spaced' => ['PIX 07 389 136 0001 85 SOARES', 'PIX [CNPJ] SOARES'],
]);

it('masks bank branch and account numbers keeping the labels', function (string $text, string $expected) {
    expect(mask($text))->toBe($expected);
})->with([
    'AG and CC' => ['TED AG 1234 CC 12345-6 JOAO', 'TED AG [AGENCIA] CC [CONTA] JOAO'],
    'AGENCIA and CONTA' => ['TED AGENCIA 0001 CONTA 123456-7', 'TED AGENCIA [AGENCIA] CONTA [CONTA]'],
    'with colons and C/C' => ['DOC AG: 1234-5 C/C: 98765-4', 'DOC AG: [AGENCIA] C/C: [CONTA]'],
    'C/C alone' => ['TRANSF C/C 12345-6', 'TRANSF C/C [CONTA]'],
    'CONTA alone' => ['TRANSF CONTA 12345678-9 MARIA', 'TRANSF CONTA [CONTA] MARIA'],
    'accented and lowercase' => ['ted agência 1234 conta 55555-0', 'ted agência [AGENCIA] conta [CONTA]'],
    'AGÊNCIA uppercase' => ['TED AGÊNCIA 1234 CONTA 55555-0', 'TED AGÊNCIA [AGENCIA] CONTA [CONTA]'],
    'dotted labels' => ['TED AG. 1234 CC. 12345-6', 'TED AG. [AGENCIA] CC. [CONTA]'],
    'CONTA CORRENTE' => ['TED CONTA CORRENTE 12345-6', 'TED CONTA CORRENTE [CONTA]'],
    'dotted account' => ['TED CONTA 12.345-6 JOAO', 'TED CONTA [CONTA] JOAO'],
    'dotted long account' => ['TED CC 1.234.567-8', 'TED CC [CONTA]'],
    'account before punctuation' => ['TED CONTA 12345-6, MARIA. CC 7654-3.', 'TED CONTA [CONTA], MARIA. CC [CONTA].'],
]);

it('masks several documents in the same text', function () {
    expect(mask('TED 803.802.851-19 PARA 07.389.136/0001-85 AG 1234 CC 12345-6 E 80380285119'))
        ->toBe('TED [CPF] PARA [CNPJ] AG [AGENCIA] CC [CONTA] E [CPF]');
});

it('leaves text without documents unchanged', function (string $text) {
    expect(mask($text))->toBe($text);
})->with([
    'plain' => ['PAG BOLETO CEMIG'],
    'amount' => ['PAG 1.234,56 REF 4.653,18'],
    'date' => ['PAG BOLETO VENC 05/11/2026'],
    'short number' => ['TARIFA TED 2'],
    'card purchase' => ['99 *POP'],
    'invoice number' => ['PAG NF 123456 FORNECEDOR'],
    'AG inside a word' => ['PIX ENVIADO DE AGUIAR LTDA'],
    'CONTA without number' => ['TARIFA MANUTENCAO CONTA'],
    'CONTA followed by a word' => ['PAG CONTA DE LUZ 2026'],
    'twelve digits' => ['BOLETO 123456789012'],
    'fifteen digits' => ['CODIGO 123456789012345'],
    'barcode' => ['PAG 34191790010104351004791020150008291070026000'],
    'empty' => [''],
    'amount after CONTA' => ['PAG CONTA 1.234,56'],
    'large amount after CONTA' => ['PAG CONTA 1.234.567,89'],
    'phone number' => ['RECARGA 11 98765 4321'],
]);

it('masks every CPF and CNPJ in the evaluation dataset', function () {
    $rows = [];
    foreach (glob(__DIR__.'/../../evals/dataset/*.csv') as $file) {
        foreach (array_slice(file($file, FILE_IGNORE_NEW_LINES), 1) as $line) {
            $rows[] = explode(';', $line)[1];
        }
    }
    $withDocument = array_filter($rows, fn (string $d) => preg_match('/\d{2,3}\.\d{3}\.\d{3}[\/-]/', $d));

    expect($withDocument)->toHaveCount(20);

    foreach ($withDocument as $description) {
        $masked = mask($description);

        expect($masked)->toMatch('/\[(CPF|CNPJ)\]/')
            ->not->toMatch('/\d{3}\.\d{3}/')
            ->not->toMatch('/\d{11}/');
    }
});

it('still masks when the text has invalid UTF-8', function () {
    expect(mask("PIX \xC3 803.802.851-19 AG 1234"))->toBe('PIX ? [CPF] AG [AGENCIA]');
});
