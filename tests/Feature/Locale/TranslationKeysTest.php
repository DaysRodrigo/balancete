<?php

use App\Ai\AskQuestion;
use App\Filament\Pages\Questions;
use App\Models\Transaction;

/** Every literal key passed to __() in app/ and resources/views, plus the constants translated on display (fixed reasons, tool labels, the empty answer). */
function usedTranslationKeys(): array
{
    $keys = [...Transaction::FIXED_REASONS, ...array_values(Questions::TOOL_LABELS), AskQuestion::EMPTY_ANSWER];
    foreach ([base_path('app'), resource_path('views')] as $dir) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            preg_match_all("/__\(\s*'((?:[^'\\\\]|\\\\.)*)'/", file_get_contents($file->getPathname()), $matches);
            foreach ($matches[1] as $key) {
                $keys[] = stripslashes($key);
            }
        }
    }

    return array_values(array_unique($keys));
}

it('has a pt-BR translation for every key the app uses', function () {
    $translations = json_decode(file_get_contents(lang_path('pt_BR.json')), true, flags: JSON_THROW_ON_ERROR);

    $missing = array_values(array_filter(usedTranslationKeys(), fn (string $key) => ! array_key_exists($key, $translations)));

    expect(usedTranslationKeys())->not->toBeEmpty()
        ->and($missing)->toBe([]);
});
