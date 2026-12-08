<?php

namespace App\Filament\Resources\Imports;

use App\Actions\ImportStatement;
use App\Filament\Resources\Imports\Pages\CreateImport;
use App\Filament\Resources\Imports\Pages\ListImports;
use App\Models\Import;
use BackedEnum;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Upload and history of bank statements. Imports are never edited or deleted here. */
class ImportResource extends Resource
{
    protected static ?string $model = Import::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUpTray;

    protected static ?int $navigationSort = 2;

    public static function getModelLabel(): string
    {
        return __('import');
    }

    public static function getPluralModelLabel(): string
    {
        return __('imports');
    }

    public static function getNavigationLabel(): string
    {
        return __('Imports');
    }

    /** Select value that reveals the new account name field; never stored as an account. */
    public const NEW_ACCOUNT = '__new__';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            // Kept as a temporary upload: ImportStatement validates it and decides where it is stored.
            FileUpload::make('file')
                ->label(__('Statement (CSV)'))
                ->required()
                ->storeFiles(false)
                ->maxSize(ImportStatement::MAX_BYTES / 1024)
                ->rules(['extensions:csv'])
                ->helperText(__('A UTF-8 .csv file, up to 5 MB, with the header data;descricao;valor.')),
            // Picking an existing account avoids "Banco X" vs "banco x" splitting one account in two.
            Select::make('account')
                ->label(__('Account'))
                ->options(fn () => [
                    ...Import::query()->distinct()->orderBy('account')->pluck('account', 'account')->all(),
                    self::NEW_ACCOUNT => __('New account…'),
                ])
                ->default(fn () => Import::query()->exists() ? null : self::NEW_ACCOUNT)
                ->required()
                ->live(),
            TextInput::make('new_account')
                ->label(__('New account name'))
                ->visible(fn (Get $get) => $get('account') === self::NEW_ACCOUNT)
                ->required()
                ->maxLength(ImportStatement::MAX_ACCOUNT_LENGTH),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('file_name')->label(__('File'))->searchable(),
                TextColumn::make('account')->label(__('Account'))->searchable(),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state) => match ($state) {
                        'pending' => __('Queued'),
                        'processing' => __('Processing'),
                        'done' => __('Done'),
                        'failed' => __('Failed'),
                        default => $state,
                    })
                    ->color(fn (string $state) => match ($state) {
                        'done' => 'success',
                        'failed' => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('rows_read')->label(__('Rows read'))->numeric(),
                TextColumn::make('rows_new')->label(__('New rows'))->numeric(),
                TextColumn::make('rows_duplicated')->label(__('Duplicated rows'))->numeric(),
                TextColumn::make('rows_failed')->label(__('Invalid rows'))->numeric(),
                TextColumn::make('created_at')->label(__('Uploaded at'))->dateTime('d/m/Y H:i')->sortable(),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListImports::route('/'),
            'create' => CreateImport::route('/create'),
        ];
    }
}
