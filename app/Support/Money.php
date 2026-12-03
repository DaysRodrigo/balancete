<?php

namespace App\Support;

/** Money as integer cents. Never goes through a float. */
class Money
{
    /** Up to 13 digits of reais: the cents always fit in a bigint. */
    private const REAIS_PATTERN = '/^\d{1,13}(\.\d{1,2})?$/';

    /** "-1.234,56" */
    public static function decimal(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        // As a string, so PHP_INT_MIN does not overflow abs().
        $digits = str_pad(ltrim((string) $cents, '-'), 3, '0', STR_PAD_LEFT);
        $reais = strrev(implode('.', str_split(strrev(substr($digits, 0, -2)), 3)));

        return $sign.$reais.','.substr($digits, -2);
    }

    /** "R$ 1.234,56", "-R$ 1.234,56" */
    public static function format(int $cents): string
    {
        return ($cents < 0 ? '-' : '').'R$ '.ltrim(self::decimal($cents), '-');
    }

    /**
     * Reais as the LLM sends them ("500", "1234.56", 500, 1234.56) to cents.
     * A float is read through its shortest round-trip representation, never multiplied.
     * Null when it is not a non-negative amount with at most 2 decimals.
     */
    public static function reaisToCents(mixed $reais): ?int
    {
        if (is_float($reais)) {
            if (! is_finite($reais)) {
                return null;
            }
            $reais = preg_replace('/\.0$/', '', var_export($reais, true));
        }

        if (is_int($reais)) {
            $reais = (string) $reais;
        }

        if (! is_string($reais) || ! preg_match(self::REAIS_PATTERN, $reais)) {
            return null;
        }

        return (int) bcmul($reais, '100', 0);
    }
}
