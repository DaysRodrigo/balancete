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

    protected static ?string $modelLabel = 'importação';

    protected static ?string $pluralModelLabel = 'importações';

    protected static ?string $navigationLabel = 'Importações';

    protected static ?int $navigationSort = 2;

    /** Select value that reveals the new account name field; never stored as an account. */
    public const NEW_ACCOUNT = '__new__';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            // Kept as a temporary upload: ImportStatement validates it and decides where it is stored.
            FileUpload::make('file')
                ->label('Extrato (CSV)')
                ->required()
                ->storeFiles(false)
                ->maxSize(ImportStatement::MAX_BYTES / 1024)
                ->rules(['extensions:csv'])
                ->helperText('Arquivo .csv em UTF-8, até 5 MB, cabeçalho data;descricao;valor.'),
            // Picking an existing account avoids "Banco X" vs "banco x" splitting one account in two.
            Select::make('account')
                ->label('Conta')
                ->options(fn () => [
                    ...Import::query()->distinct()->orderBy('account')->pluck('account', 'account')->all(),
                    self::NEW_ACCOUNT => 'Nova conta…',
                ])
                ->default(fn () => Import::query()->exists() ? null : self::NEW_ACCOUNT)
                ->required()
                ->live(),
            TextInput::make('new_account')
                ->label('Nome da nova conta')
                ->visible(fn (Get $get) => $get('account') === self::NEW_ACCOUNT)
                ->required()
                ->maxLength(ImportStatement::MAX_ACCOUNT_LENGTH),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('file_name')->label('Arquivo')->searchable(),
                TextColumn::make('account')->label('Conta')->searchable(),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => match ($state) {
                        'pending' => 'Na fila',
                        'processing' => 'Processando',
                        'done' => 'Concluída',
                        'failed' => 'Falhou',
                        default => $state,
                    })
                    ->color(fn (string $state) => match ($state) {
                        'done' => 'success',
                        'failed' => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('rows_read')->label('Lidas')->numeric(),
                TextColumn::make('rows_new')->label('Novas')->numeric(),
                TextColumn::make('rows_duplicated')->label('Duplicadas')->numeric(),
                TextColumn::make('rows_failed')->label('Inválidas')->numeric(),
                TextColumn::make('created_at')->label('Enviada em')->dateTime('d/m/Y H:i')->sortable(),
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
