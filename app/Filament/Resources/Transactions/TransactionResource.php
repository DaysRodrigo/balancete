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

    protected static ?int $navigationSort = 1;

    public static function getModelLabel(): string
    {
        return __('transaction');
    }

    public static function getPluralModelLabel(): string
    {
        return __('transactions');
    }

    public static function getNavigationLabel(): string
    {
        return __('Transactions');
    }

    /** @return array<string, string> */
    public static function sources(): array
    {
        return ['rule' => __('Rule'), 'llm' => 'LLM', 'user' => __('User')];
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('id')->label('ID'),
            TextEntry::make('occurred_on')->label(__('Date'))->date('d/m/Y'),
            TextEntry::make('description_raw')->label(__('Description'))->columnSpanFull(),
            TextEntry::make('amount_cents')
                ->label(__('Amount'))
                ->formatStateUsing(fn (Transaction $record) => Money::format($record->direction === 'out' ? -$record->amount_cents : $record->amount_cents)),
            TextEntry::make('category.name')->label(__('Category'))->placeholder(__('Uncategorized')),
            TextEntry::make('category_source')
                ->label(__('Source'))
                ->formatStateUsing(fn (string $state) => self::sources()[$state] ?? $state)
                ->placeholder('-'),
            TextEntry::make('confidence')
                ->label(__('Confidence'))
                ->formatStateUsing(fn (string $state) => str_replace('.', ',', $state))
                ->placeholder('-'),
            TextEntry::make('import.account')->label(__('Account')),
            TextEntry::make('reason')->label(__('Reason'))->formatStateUsing(fn (Transaction $record) => $record->displayReason())->placeholder('-')->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('occurred_on')->label(__('Date'))->date('d/m/Y')->sortable(),
                TextColumn::make('description_raw')->label(__('Description'))->searchable(['description_normalized'])->wrap(),
                TextColumn::make('amount_cents')
                    ->label(__('Amount'))
                    ->alignEnd()
                    ->formatStateUsing(fn (Transaction $record) => Money::format($record->direction === 'out' ? -$record->amount_cents : $record->amount_cents)),
                TextColumn::make('category.name')->label(__('Category'))->placeholder(__('Uncategorized')),
                TextColumn::make('category_source')
                    ->label(__('Source'))
                    ->badge()
                    ->formatStateUsing(fn (string $state) => self::sources()[$state] ?? $state),
                TextColumn::make('confidence')
                    ->label(__('Confidence'))
                    ->formatStateUsing(fn (string $state) => str_replace('.', ',', $state)),
                TextColumn::make('reason')->label(__('Reason'))->formatStateUsing(fn (Transaction $record) => $record->displayReason())->limit(80)->wrap(),
            ])
            ->defaultSort('occurred_on', 'desc')
            ->filters([
                SelectFilter::make('category_id')->label(__('Category'))->relationship('category', 'name'),
                SelectFilter::make('category_source')->label(__('Source'))->options(self::sources()),
            ])
            ->recordActions([
                self::confirmAction(),
                self::correctAction(),
                Action::make('createRule')
                    ->label(__('Create rule'))
                    ->icon(Heroicon::OutlinedBolt)
                    ->color('gray')
                    ->modalSubmitActionLabel(__('Create rule'))
                    ->modalDescription(__('Every transaction whose description contains the pattern gets the category, without going through the LLM. It also applies to those already imported that came from the LLM or have no category; the ones you labeled do not change.'))
                    ->schema([
                        TextInput::make('pattern')
                            ->label(__('Pattern'))
                            ->helperText(__('Compared without accents, in lowercase and with single spaces.'))
                            ->required()
                            ->maxLength(255)
                            ->rule(fn () => function (string $attribute, mixed $value, Closure $fail) {
                                if (strlen(Transaction::normalizeDescription((string) $value)) < CategoryRule::MIN_PATTERN_LENGTH) {
                                    $fail(__('The pattern must be at least :min characters long.', ['min' => CategoryRule::MIN_PATTERN_LENGTH]));
                                }
                            }),
                        Select::make('category_id')
                            ->label(__('Category'))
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
                            ->title(__('Rule created'))
                            ->body(match ($updated) {
                                0 => __('No transactions updated.'),
                                1 => __('1 transaction updated.'),
                                default => __(':count transactions updated.', ['count' => $updated]),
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
            ->label(__('Confirm'))
            ->icon(Heroicon::OutlinedCheck)
            ->color('success')
            ->disabled(fn (Transaction $record) => $record->category_id === null)
            // Confirming a user label would only overwrite "Corrigido" with "Confirmado".
            ->hidden(fn (Transaction $record) => $record->category_source === 'user')
            ->action(function (Transaction $record) {
                $record->labelByUser($record->category_id, Transaction::REASON_CONFIRMED);
                self::suggestRule($record);
            });
    }

    /** Shared by the list and the detail page. */
    public static function correctAction(): Action
    {
        return Action::make('correct')
            ->label(__('Correct'))
            ->icon(Heroicon::OutlinedPencilSquare)
            ->modalSubmitActionLabel(__('Correct'))
            ->schema([
                // Any category: the user may know better than the direction-based filter of the LLM.
                Select::make('category_id')
                    ->label(__('Category'))
                    ->options(fn () => Category::orderBy('name')->pluck('name', 'id'))
                    ->required(),
            ])
            ->fillForm(fn (Transaction $record) => ['category_id' => $record->category_id])
            ->action(function (Transaction $record, array $data) {
                $record->labelByUser((int) $data['category_id'], Transaction::REASON_CORRECTED);
                self::suggestRule($record);
            });
    }

    private static function suggestRule(Transaction $transaction): void
    {
        if (! CategoryRule::shouldSuggestFor($transaction)) {
            return;
        }

        Notification::make()
            ->title(__('Create a rule?'))
            ->body(__('You have already put :count transactions with this description in the same category.', ['count' => CategoryRule::SUGGEST_AFTER]))
            ->info()
            ->persistent()
            ->actions([
                Action::make('createRule')
                    ->label(__('Create rule'))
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
