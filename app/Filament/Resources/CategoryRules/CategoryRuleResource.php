<?php

namespace App\Filament\Resources\CategoryRules;

use App\Filament\Resources\CategoryRules\Pages\ListCategoryRules;
use App\Models\CategoryRule;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * The rules, to see and to delete. A rule is created from a transaction (Criar regra) and
 * changed by deleting it and creating it again, so "apply on creation" stays the only path.
 * Deleting does not touch the transactions it labeled: they keep their category.
 */
class CategoryRuleResource extends Resource
{
    protected static ?string $model = CategoryRule::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBolt;

    protected static ?int $navigationSort = 5;

    public static function getModelLabel(): string
    {
        return __('rule');
    }

    public static function getPluralModelLabel(): string
    {
        return __('rules');
    }

    public static function getNavigationLabel(): string
    {
        return __('Rules');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('pattern')->label(__('Pattern'))->searchable()->wrap(),
                TextColumn::make('category.name')->label(__('Category')),
                TextColumn::make('created_at')->label(__('Created at'))->date('d/m/Y')->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->recordActions([
                DeleteAction::make()
                    ->modalDescription(__('The transactions this rule already labeled keep their category; only the next imports stop using it.')),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCategoryRules::route('/'),
        ];
    }
}
