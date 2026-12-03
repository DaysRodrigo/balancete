<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

const STATEMENT_HEADER = "data;descricao;valor;categoria\n";

function tempCsv(string $content, string $name = 'extrato.csv'): string
{
    $dir = sys_get_temp_dir().'/import-'.bin2hex(random_bytes(6));
    mkdir($dir);
    file_put_contents("$dir/$name", $content);

    return "$dir/$name";
}
