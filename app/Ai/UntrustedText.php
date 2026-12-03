<?php

namespace App\Ai;

use App\Actions\CategorizeTransaction;
use App\Models\Transaction;

/**
 * Statement text on its way to an LLM: masked, cut short, and replaced when it reads
 * like an instruction to the model (the same markers the categorization uses).
 */
class UntrustedText
{
    public const MAX_LENGTH = 80;

    public const SUSPICIOUS = '[descrição suspeita]';

    public static function forModel(string $text): string
    {
        if (CategorizeTransaction::looksLikeInstruction(Transaction::normalizeDescription($text))) {
            return self::SUSPICIOUS;
        }

        // Masked before the cut, so a cut never leaves part of a document number behind.
        return mb_substr((new SensitiveDataMasker)->mask($text), 0, self::MAX_LENGTH);
    }
}
