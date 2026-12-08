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

    protected static ?string $modelLabel = 'regra';

    protected static ?string $pluralModelLabel = 'regras';

    protected static ?string $navigationLabel = 'Regras';

    protected static ?int $navigationSort = 5;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('pattern')->label('Padrão')->searchable()->wrap(),
                TextColumn::make('category.name')->label('Categoria'),
                TextColumn::make('created_at')->label('Criada em')->date('d/m/Y')->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->recordActions([
                DeleteAction::make()
                    ->modalDescription('As transações que esta regra já rotulou continuam com a categoria; só as próximas importações deixam de usá-la.'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCategoryRules::route('/'),
        ];
    }
}
