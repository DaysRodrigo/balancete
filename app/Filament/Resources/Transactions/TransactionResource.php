<?php

namespace App\Filament\Resources\Transactions;

use App\Filament\Resources\Transactions\Pages\ListTransactions;
use App\Filament\Resources\Transactions\Pages\ViewTransaction;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\Transaction;
use App\Support\Money;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/**
 * The review queue and the user corrections. Description and reason come from the
 * statement and from the LLM: untrusted, so they are always rendered as escaped text.
 */
class TransactionResource extends Resource
{
    protected static ?string $model = Transaction::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?string $modelLabel = 'transação';

    protected static ?string $pluralModelLabel = 'transações';

    protected static ?string $navigationLabel = 'Transações';

    protected static ?int $navigationSort = 1;

    public const SOURCES = ['rule' => 'Regra', 'llm' => 'LLM', 'user' => 'Usuário'];

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('id')->label('ID'),
            TextEntry::make('occurred_on')->label('Data')->date('d/m/Y'),
            TextEntry::make('description_raw')->label('Descrição')->columnSpanFull(),
            TextEntry::make('amount_cents')
                ->label('Valor')
                ->formatStateUsing(fn (Transaction $record) => Money::format($record->direction === 'out' ? -$record->amount_cents : $record->amount_cents)),
            TextEntry::make('category.name')->label('Categoria')->placeholder('Sem categoria'),
            TextEntry::make('category_source')
                ->label('Origem')
                ->formatStateUsing(fn (string $state) => self::SOURCES[$state] ?? $state)
                ->placeholder('-'),
            TextEntry::make('confidence')
                ->label('Confiança')
                ->formatStateUsing(fn (string $state) => str_replace('.', ',', $state))
                ->placeholder('-'),
            TextEntry::make('import.account')->label('Conta'),
            TextEntry::make('reason')->label('Motivo')->placeholder('-')->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('occurred_on')->label('Data')->date('d/m/Y')->sortable(),
                TextColumn::make('description_raw')->label('Descrição')->searchable(['description_normalized'])->wrap(),
                TextColumn::make('amount_cents')
                    ->label('Valor')
                    ->alignEnd()
                    ->formatStateUsing(fn (Transaction $record) => Money::format($record->direction === 'out' ? -$record->amount_cents : $record->amount_cents)),
                TextColumn::make('category.name')->label('Categoria')->placeholder('Sem categoria'),
                TextColumn::make('category_source')
                    ->label('Origem')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => self::SOURCES[$state] ?? $state),
                TextColumn::make('confidence')
                    ->label('Confiança')
                    ->formatStateUsing(fn (string $state) => str_replace('.', ',', $state)),
                TextColumn::make('reason')->label('Motivo')->limit(80)->wrap(),
            ])
            ->defaultSort('occurred_on', 'desc')
            ->filters([
                SelectFilter::make('category_id')->label('Categoria')->relationship('category', 'name'),
                SelectFilter::make('category_source')->label('Origem')->options(self::SOURCES),
            ])
            ->recordActions([
                self::confirmAction(),
                self::correctAction(),
                Action::make('createRule')
                    ->label('Criar regra')
                    ->icon(Heroicon::OutlinedBolt)
                    ->color('gray')
                    ->modalSubmitActionLabel('Criar regra')
                    ->modalDescription('Toda transação cuja descrição contiver o padrão recebe a categoria, sem passar pelo LLM. Vale também para as já importadas que vieram do LLM ou estão sem categoria; as que você rotulou não mudam.')
                    ->schema([
                        TextInput::make('pattern')
                            ->label('Padrão')
                            ->helperText('Comparado sem acentos, em minúsculas e com espaços simples.')
                            ->required()
                            ->maxLength(255)
                            ->rule(fn () => function (string $attribute, mixed $value, Closure $fail) {
                                if (strlen(Transaction::normalizeDescription((string) $value)) < CategoryRule::MIN_PATTERN_LENGTH) {
                                    $fail('O padrão precisa ter pelo menos '.CategoryRule::MIN_PATTERN_LENGTH.' caracteres.');
                                }
                            }),
                        Select::make('category_id')
                            ->label('Categoria')
                            ->options(fn () => Category::orderBy('name')->pluck('name', 'id'))
                            ->required(),
                    ])
                    ->fillForm(fn (Transaction $record) => [
                        'pattern' => $record->description_normalized,
                        'category_id' => $record->category_id,
                    ])
                    ->action(function (array $data) {
                        $updated = CategoryRule::create(['pattern' => $data['pattern'], 'category_id' => (int) $data['category_id']])->applyToExisting();
                        Notification::make()
                            ->title('Regra criada')
                            ->body(match ($updated) {
                                0 => 'Nenhuma transação atualizada.',
                                1 => '1 transação atualizada.',
                                default => "{$updated} transações atualizadas.",
                            })
                            ->success()
                            ->send();
                    }),
            ]);
    }

    /** Shared by the list and the detail page. */
    public static function confirmAction(): Action
    {
        return Action::make('confirm')
            ->label('Confirmar')
            ->icon(Heroicon::OutlinedCheck)
            ->color('success')
            ->disabled(fn (Transaction $record) => $record->category_id === null)
            // Confirming a user label would only overwrite "Corrigido" with "Confirmado".
            ->hidden(fn (Transaction $record) => $record->category_source === 'user')
            ->action(function (Transaction $record) {
                $record->labelByUser($record->category_id, 'Confirmado pelo usuário');
                self::suggestRule($record);
            });
    }

    /** Shared by the list and the detail page. */
    public static function correctAction(): Action
    {
        return Action::make('correct')
            ->label('Corrigir')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->schema([
                // Any category: the user may know better than the direction-based filter of the LLM.
                Select::make('category_id')
                    ->label('Categoria')
                    ->options(fn () => Category::orderBy('name')->pluck('name', 'id'))
                    ->required(),
            ])
            ->fillForm(fn (Transaction $record) => ['category_id' => $record->category_id])
            ->action(function (Transaction $record, array $data) {
                $record->labelByUser((int) $data['category_id'], 'Corrigido pelo usuário');
                self::suggestRule($record);
            });
    }

    private static function suggestRule(Transaction $transaction): void
    {
        if (! CategoryRule::shouldSuggestFor($transaction)) {
            return;
        }

        Notification::make()
            ->title('Criar regra?')
            ->body('Você já classificou '.CategoryRule::SUGGEST_AFTER.' transações com esta descrição na mesma categoria.')
            ->info()
            ->persistent()
            ->actions([
                Action::make('createRule')
                    ->label('Criar regra')
                    ->button()
                    ->url(self::getUrl('index', [
                        'tab' => 'all',
                        'tableAction' => 'createRule',
                        'tableActionRecord' => $transaction->getKey(),
                    ])),
            ])
            ->send();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTransactions::route('/'),
            'view' => ViewTransaction::route('/{record}'),
        ];
    }
}
