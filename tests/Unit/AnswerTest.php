<?php

use App\Ai\Answer;

function answerWith(string $text, array $results): Answer
{
    return new Answer($text, array_map(fn (array $result) => ['name' => 'tool', 'arguments' => [], 'result' => $result], $results), []);
}

it('accepts amounts found in any formatted value of the tool results, by absolute value', function () {
    $answer = answerWith('Gastou R$1.234,56, saíram -R$ 10,00, a conta é R$ 5,00 e o total R$ 3.000.', [
        ['category' => 'Transporte', 'formatted' => 'R$ 1.234,56', 'money_out_formatted' => 'R$ 10,00'],
        ['transactions' => [['id' => 1, 'formatted' => '-R$ 5,00']]],
        ['counterparties' => [['counterparty' => 'x', 'formatted' => 'R$ 3.000,00']]],
    ]);

    expect($answer->unverifiedAmounts())->toBe([]);
});

it('lists the amounts that no tool returned, once each', function () {
    $answer = answerWith('O saldo é R$ 0,00; repito, R$ 0,00, e Transporte deu R$ 1.234,56 e não R$ 1.234,57.', [
        ['category' => 'Transporte', 'formatted' => 'R$ 1.234,56', 'total_cents' => 0],
    ]);

    expect($answer->unverifiedAmounts())->toBe(['R$ 0,00', 'R$ 1.234,57']);
});

it('does not take cents fields, error messages or descriptions as a source', function () {
    $answer = answerWith('Foi R$ 50,00.', [
        ['total_cents' => 5000, 'error' => 'R$ 50,00', 'transactions' => [['description' => 'PAGO R$ 50,00', 'formatted' => 'R$ 1,00']]],
    ]);

    expect($answer->unverifiedAmounts())->toBe(['R$ 50,00']);
});

it('flags every amount when no tool ran', function () {
    expect(answerWith('O saldo é R$ 1.000.000,00.', [])->unverifiedAmounts())->toBe(['R$ 1.000.000,00'])
        ->and(answerWith('Não sei.', [])->unverifiedAmounts())->toBe([]);
});
