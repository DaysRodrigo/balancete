<?php

/** Fake data must be provably fake: no CPF/CNPJ in the repo may pass the check-digit test (hasValidCheckDigits in Pest.php). */
it('accepts exactly one pair of check digits per base, never the one used in tests', function (string $base, string $usedInTests) {
    $valid = array_values(array_filter(range(0, 99), fn (int $n) => hasValidCheckDigits($base.str_pad((string) $n, 2, '0', STR_PAD_LEFT))));

    expect($valid)->toHaveCount(1)
        ->and(hasValidCheckDigits($base.$usedInTests))->toBeFalse();
})->with([
    'CPF' => ['803802851', '19'],
    'CNPJ' => ['073891360001', '85'],
]);

it('has no CPF or CNPJ with valid check digits in the repo', function () {
    $found = [];
    $base = dirname(__DIR__, 2);
    foreach (['app', 'database', 'evals', 'tests', 'docs', 'README.md'] as $root) {
        $path = $base.'/'.$root;
        $files = is_file($path) ? [$path] : iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)));
        foreach ($files as $file) {
            $file = (string) $file;
            if (preg_match('/\.(png|jpg|gif)$/', $file) || str_contains($file, '/evals/results/')) {
                continue;
            }
            preg_match_all('/\b\d{3}[ .]?\d{3}[ .]?\d{3}[ .\/-]?\d{2}\b|\b\d{2}[ .]?\d{3}[ .]?\d{3}[ \/]?\d{4}[ -]?\d{2}\b/', file_get_contents($file), $m);
            foreach ($m[0] as $number) {
                if (hasValidCheckDigits(preg_replace('/\D/', '', $number))) {
                    $found[] = str_replace($base.'/', '', $file).": $number";
                }
            }
        }
    }

    expect($found)->toBe([]);
});
