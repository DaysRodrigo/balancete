<?php

namespace App\Support;

/** Money as integer cents. Never goes through a float. */
class Money
{
    /** Up to 13 digits of reais: the cents always fit in a bigint. */
    private const REAIS_PATTERN = '/^\d{1,13}(\.\d{1,2})?$/';

    /** "R$ 1.234,56", "R$1.234,56", "-R$ 10,00", "R$ 100" as people and models write them. */
    private const BRL = '(?:-[ \x{00A0}]?)?R\$[ \x{00A0}]?(\d{1,3}(?:\.\d{3})+|\d+)(?:,(\d{2}))?';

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

    /**
     * Reais as a person types them in a pt-BR form ("1.234,56", "1234,5", "R$ 129,90") to cents.
     * A dot is only ever a thousands separator, so "12.50" is rejected, not guessed.
     */
    public static function typedReaisToCents(string $typed): ?int
    {
        if (! preg_match('/^(?:R\$ ?)?(\d{1,3}(?:\.\d{3})+|\d+)(?:,(\d{1,2}))?$/', trim($typed), $match)) {
            return null;
        }

        return self::reaisToCents(str_replace('.', '', $match[1]).(isset($match[2]) ? '.'.$match[2] : ''));
    }

    /**
     * Every BRL amount written in a text, as written, in order.
     *
     * @return list<string>
     */
    public static function brlAmountsIn(string $text): array
    {
        preg_match_all('/'.self::BRL.'(?!\d)/u', $text, $matches);

        return $matches[0];
    }

    /** "R$ 1.234,56" or "-R$ 1.234,56" to 123456: the absolute value, digits only, no float. */
    public static function brlToCents(string $written): ?int
    {
        if (! preg_match('/^'.self::BRL.'$/u', $written, $match)) {
            return null;
        }

        $reais = ltrim(str_replace('.', '', $match[1]), '0');
        if (strlen($reais) > 13) {
            return null;
        }

        return (int) ($reais.(($match[2] ?? '') !== '' ? $match[2] : '00'));
    }
}
