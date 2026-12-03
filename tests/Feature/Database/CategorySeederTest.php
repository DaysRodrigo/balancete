<?php

use App\Models\Category;
use Database\Seeders\CategorySeeder;
use Illuminate\Support\Facades\Artisan;

it('runs migrate:fresh --seed cleanly', function () {
    $exitCode = Artisan::call('migrate:fresh', ['--seed' => true]);

    expect($exitCode)->toBe(0)
        ->and(Category::count())->toBe(11);
});

it('seeds 2 income and 9 expense system categories', function () {
    $this->seed(CategorySeeder::class);

    expect(Category::where('type', 'income')->pluck('name')->sort()->values()->all())
        ->toBe(['Outras receitas', 'Vendas'])
        ->and(Category::where('type', 'expense')->count())->toBe(9)
        ->and(Category::where('name', 'Tarifas bancárias')->exists())->toBeTrue()
        ->and(Category::where('name', 'Alimentação')->exists())->toBeTrue()
        ->and(Category::where('is_system', false)->count())->toBe(0);
});

it('does not duplicate categories when seeded twice', function () {
    $this->seed(CategorySeeder::class);
    $this->seed(CategorySeeder::class);

    expect(Category::count())->toBe(11);
});
