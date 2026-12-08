<?php

namespace App\Filament\Resources\Bills;

use App\Actions\ReconcileBills;
use App\Filament\Resources\Bills\Pages\CreateBill;
use App\Filament\Resources\Bills\Pages\EditBill;
use App\Filament\Resources\Bills\Pages\ListBills;
use App\Models\Bill;
use App\Models\Transaction;
use App\Support\Money;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;

/**
 * Bills to pay and to receive, and their reconciliation with the statement. The status
 * only changes through a reconciliation; a paid bill is no longer edited or deleted (no undo).
 */
class BillResource extends Resource
{
    protected static ?string $model = Bill::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?int $navigationSort = 4;

    public static function getModelLabel(): string
    {
        return __('bill');
    }

    public static function getPluralModelLabel(): string
    {
        return __('bills');
    }

    public static function getNavigationLabel(): string
    {
        return __('Bills');
    }

    /** @return array<string, string> */
    public static function directions(): array
    {
        return ['out' => __('To pay'), 'in' => __('To receive')];
    }

    /** @return array<string, string> */
    public static function statuses(): array
    {
        return ['open' => __('Open'), 'paid' => __('Paid')];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('counterparty')->label(__('Counterparty'))->required()->maxLength(255),
            // Typed in reais, stored in cents: parsed as text, never through a float.
            TextInput::make('amount_cents')
                ->label(__('Amount (R$)'))
                ->placeholder('1.234,56')
                ->required()
                ->formatStateUsing(fn (?int $state) => $state === null ? null : Money::decimal($state))
                ->dehydrateStateUsing(fn (string $state) => Money::typedReaisToCents($state))
                ->rule(fn () => function (string $attribute, mixed $value, Closure $fail) {
                    if (! is_string($value) || ! (Money::typedReaisToCents($value) > 0)) {
                        $fail(__('Enter an amount greater than zero in the format 1.234,56.'));
                    }
                }),
            DatePicker::make('due_on')->label(__('Due date'))->required(),
            Select::make('direction')->label(__('Direction'))->options(self::directions())->default('out')->required(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('counterparty')->label(__('Counterparty'))->searchable()->wrap(),
                TextColumn::make('amount_cents')
                    ->label(__('Amount'))
                    ->alignEnd()
                    ->formatStateUsing(fn (int $state) => Money::format($state)),
                TextColumn::make('due_on')->label(__('Due date'))->date('d/m/Y')->sortable(),
                TextColumn::make('direction')
                    ->label(__('Direction'))
                    ->badge()
                    ->formatStateUsing(fn (string $state) => self::directions()[$state] ?? $state),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state) => self::statuses()[$state] ?? $state)
                    ->color(fn (string $state) => $state === 'paid' ? 'success' : 'warning'),
                TextColumn::make('reconciliation.transaction.description_raw')
                    ->label(__('Reconciled with'))
                    ->formatStateUsing(fn (Bill $record) => self::transactionLabel($record->reconciliation->transaction, withAmount: false))
                    ->placeholder('-')
                    ->wrap(),
            ])
            ->defaultSort('due_on')
            ->filters([
                SelectFilter::make('status')->label(__('Status'))->options(self::statuses()),
            ])
            ->recordActions([
                Action::make('reconcileManually')
                    ->label(__('Reconcile manually'))
                    ->modalSubmitActionLabel(__('Reconcile'))
                    ->icon(Heroicon::OutlinedLink)
                    ->visible(fn (Bill $record) => $record->status === 'open')
                    ->disabled(fn (Bill $record) => app(ReconcileBills::class)->candidates($record)->isEmpty())
                    ->tooltip(fn (Bill $record) => app(ReconcileBills::class)->candidates($record)->isEmpty()
                        ? __('No transaction with the same amount and direction within :days days of the due date.', ['days' => ReconcileBills::DAYS_AROUND_DUE])
                        : null)
                    ->modalDescription(__('Transactions with the same amount and direction, within :days days of the due date, not yet reconciled.', ['days' => ReconcileBills::DAYS_AROUND_DUE]))
                    ->schema([
                        // Radio, not Select: every candidate is visible at once. Only these ids are accepted.
                        Radio::make('transaction_id')
                            ->label(__('Transaction'))
                            ->options(fn (Bill $record) => app(ReconcileBills::class)->candidates($record)
                                ->mapWithKeys(fn (Transaction $t) => [$t->id => self::transactionLabel($t)]))
                            ->required(),
                    ])
                    ->action(function (Bill $record, array $data, Action $action) {
                        try {
                            app(ReconcileBills::class)->manually($record, (int) $data['transaction_id']);
                        } catch (ValidationException $e) {
                            // Paid or taken meanwhile (another tab, the import finishing).
                            Notification::make()->title(collect($e->errors())->flatten()->first())->danger()->send();
                            $action->halt();
                        }
                        Notification::make()->title(__('Bill reconciled'))->success()->send();
                    }),
                EditAction::make()->visible(fn (Bill $record) => $record->status === 'open'),
                DeleteAction::make()->visible(fn (Bill $record) => $record->status === 'open'),
            ]);
    }

    /** "11/12/2026 · PAG BOLETO ENEL SP · R$ 387,90": shown as escaped text. */
    private static function transactionLabel(Transaction $transaction, bool $withAmount = true): string
    {
        return $transaction->occurred_on->format('d/m/Y').' · '.$transaction->description_raw
            .($withAmount ? ' · '.Money::format($transaction->amount_cents) : '');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBills::route('/'),
            'create' => CreateBill::route('/create'),
            'edit' => EditBill::route('/{record}/edit'),
        ];
    }
}
