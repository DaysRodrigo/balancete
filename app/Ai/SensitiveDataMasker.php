<?php

namespace App\Ai;

/**
 * Replaces personal identifiers with tokens before any text goes to the LLM.
 * Stored data stays untouched; only what reaches the model is masked.
 */
class SensitiveDataMasker
{
    /**
     * Order matters: CNPJ before CPF so a CNPJ is not partly taken as a CPF.
     * CPF/CNPJ groups may be split by a dot or space (slash or dash before the last
     * groups), as bank exports vary. An account number may carry thousands dots, but
     * a dot or comma followed by digits after it means an amount, not an account.
     */
    private const PATTERNS = [
        '~(?<!\d)\d{2}[. ]?\d{3}[. ]?\d{3}[/ ]?\d{4}[- ]?\d{2}(?!\d)~' => '[CNPJ]',
        '~(?<!\d)\d{3}[. ]?\d{3}[. ]?\d{3}[-/. ]?\d{2}(?!\d)~' => '[CPF]',
        '~\b(AG(?:[EÊ]NCIA)?\.?:?\s*)\d{3,5}(?:-[\dX])?(?!\d)~iu' => '$1[AGENCIA]',
        '~\b((?:C/C|CC|CONTA(?:\s+CORRENTE)?)\.?:?\s*)(?:\d{1,3}(?:\.\d{3})+|\d{4,13})(?:-[\dX])?(?!\d|[.,]\d)~iu' => '$1[CONTA]',
    ];

    public function mask(string $text): string
    {
        // Invalid UTF-8 would make the /u patterns fail; scrub it so masking still runs.
        $text = mb_scrub($text, 'UTF-8');

        return preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $text) ?? '';
    }
}
