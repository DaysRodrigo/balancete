<?php

use App\Support\Money;

it('formats cents as a Brazilian decimal with integer math', function (int $cents, string $expected) {
    expect(Money::decimal($cents))->toBe($expected);
})->with([
    [0, '0,00'],
    [5, '0,05'],
    [-99, '-0,99'],
    [123456, '1.234,56'],
    [-123456, '-1.234,56'],
    [100000000, '1.000.000,00'],
    [PHP_INT_MAX, '92.233.720.368.547.758,07'],
]);

it('formats cents as reais', function (int $cents, string $expected) {
    expect(Money::format($cents))->toBe($expected);
})->with([
    [0, 'R$ 0,00'],
    [5, 'R$ 0,05'],
    [123456, 'R$ 1.234,56'],
    [-123456, '-R$ 1.234,56'],
]);

it('converts reais to cents without floats', function (string|int|float $reais, int $cents) {
    expect(Money::reaisToCents($reais))->toBe($cents);
})->with([
    ['500', 50000],
    ['1234.56', 123456],
    ['0.1', 10],
    ['0.29', 29],
    ['0', 0],
    [500, 50000],
    [1234.56, 123456],
    [0.29, 29],
    [500.0, 50000],
    ['9999999999999.99', 999999999999999],
]);

it('rejects amounts that are not plain reais with up to 2 decimals', function (mixed $reais) {
    expect(Money::reaisToCents($reais))->toBeNull();
})->with([
    'letters' => ['12,3a'],
    'comma decimal' => ['12,30'],
    'thousands separator' => ['1.234.56'],
    '3 decimals' => ['1.234'],
    '3 decimals float' => [1.234],
    'negative' => ['-5'],
    'negative int' => [-5],
    'negative float' => [-5.5],
    'empty' => [''],
    'spaces' => [' 5 '],
    'exponent' => ['1e3'],
    'exponent float' => [1e20],
    'too many digits' => ['99999999999999'],
    'infinite' => [INF],
    'not a number' => [NAN],
    'bool' => [true],
    'array' => [[5]],
    'null' => [null],
]);

it('reads an amount written in BRL as absolute cents', function (string $written, int $cents) {
    expect(Money::brlToCents($written))->toBe($cents);
})->with([
    ['R$ 1.234,56', 123456],
    ['R$1.234,56', 123456],
    ['-R$ 10,00', 1000],
    ['- R$ 10,00', 1000],
    ['R$ 0,00', 0],
    ['R$ 0,05', 5],
    ['R$ 1234,56', 123456],
    ['R$ 100', 10000],
    ['R$ 1.000.000,00', 100000000],
    ['R$ 9.999.999.999.999,99', 999999999999999],
]);

it('rejects text that is not a BRL amount', function (string $written) {
    expect(Money::brlToCents($written))->toBeNull();
})->with([
    'no symbol' => ['1.234,56'],
    'dot decimal' => ['R$ 12.5'],
    'too many digits' => ['R$ 99.999.999.999.999,00'],
    'letters' => ['R$ abc'],
]);

it('finds every BRL amount written in a text', function () {
    expect(Money::brlAmountsIn('Gastou R$1.234,56, recebeu -R$ 10,00 e R$ 7. Total: R$ 0,00.'))
        ->toBe(['R$1.234,56', '-R$ 10,00', 'R$ 7', 'R$ 0,00']);
});

it('reads reais typed in Brazilian format as cents, without floats', function (string $typed, int $cents) {
    expect(Money::typedReaisToCents($typed))->toBe($cents);
})->with([
    ['1.234,56', 123456],
    ['1234,56', 123456],
    ['1234,5', 123450],
    ['1234', 123400],
    ['0,05', 5],
    [' 129,90 ', 12990],
    ['R$ 1.234,56', 123456],
    ['R$129,90', 12990],
    ['1.000.000', 100000000],
    ['9.999.999.999.999,99', 999999999999999],
]);

it('rejects typed reais that are not in Brazilian format', function (string $typed) {
    expect(Money::typedReaisToCents($typed))->toBeNull();
})->with([
    'dot decimal' => ['12.50'],
    'bad thousands' => ['1.23,00'],
    '3 decimals' => ['1,234'],
    'negative' => ['-5,00'],
    'letters' => ['12a'],
    'empty' => [''],
    'only symbol' => ['R$'],
    'too many digits' => ['99999999999999'],
]);
