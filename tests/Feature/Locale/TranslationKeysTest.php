<?php

use App\Models\Transaction;

/** Every literal key passed to __() in app/, plus the reasons stored in English and translated on display. */
function usedTranslationKeys(): array
{
    $keys = Transaction::FIXED_REASONS;
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app')));

    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        preg_match_all("/__\(\s*'((?:[^'\\\\]|\\\\.)*)'/", file_get_contents($file->getPathname()), $matches);
        foreach ($matches[1] as $key) {
            $keys[] = stripslashes($key);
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
