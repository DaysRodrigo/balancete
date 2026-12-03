<?php

namespace App\Ai;

/**
 * Replaces personal identifiers with tokens before any text goes to the LLM.
 * Stored data stays untouched; only what reaches the model is masked.
 */
class SensitiveDataMasker
{
    /** Order matters: CNPJ before CPF so a CNPJ is not partly taken as a CPF. */
    private const PATTERNS = [
        '~(?<!\d)(?:\d{2}\.\d{3}\.\d{3}/\d{4}-\d{2}|\d{14})(?!\d)~' => '[CNPJ]',
        '~(?<!\d)(?:\d{3}\.\d{3}\.\d{3}-\d{2}|\d{11})(?!\d)~' => '[CPF]',
        '~\b(AG(?:[EÊ]NCIA)?\.?:?\s*)\d{3,5}(?:-[\dX])?(?!\d)~iu' => '$1[AGENCIA]',
        '~\b((?:C/C|CC|CONTA(?:\s+CORRENTE)?)\.?:?\s*)\d{4,13}(?:-[\dX])?(?!\d)~iu' => '$1[CONTA]',
    ];

    public function mask(string $text): string
    {
        // Invalid UTF-8 would make the /u patterns fail; scrub it so masking still runs.
        $text = mb_scrub($text, 'UTF-8');

        return preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $text) ?? '';
    }
}
