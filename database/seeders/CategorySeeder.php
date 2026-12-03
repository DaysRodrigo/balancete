<?php

namespace Database\Seeders;

use App\Models\Category;
use Illuminate\Database\Seeder;

class CategorySeeder extends Seeder
{
    private const CATEGORIES = [
        'income' => ['Vendas', 'Outras receitas'],
        'expense' => [
            'Fornecedores',
            'Aluguel',
            'Energia',
            'Telecom',
            'Tarifas bancárias',
            'Transporte',
            'Alimentação',
            'Impostos',
            'Outras despesas',
        ],
    ];

    public function run(): void
    {
        foreach (self::CATEGORIES as $type => $names) {
            foreach ($names as $name) {
                Category::updateOrCreate(['name' => $name], ['type' => $type, 'is_system' => true]);
            }
        }
    }
}
