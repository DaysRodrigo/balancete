<?php

namespace App\Filament\Resources\Bills\Pages;

use App\Actions\ReconcileBills;
use App\Filament\Resources\Bills\BillResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListBills extends ListRecords
{
    protected static string $resource = BillResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('reconcile')
                ->label('Conciliar agora')
                ->icon(Heroicon::OutlinedArrowPath)
                ->action(function () {
                    $count = app(ReconcileBills::class)->handle();
                    Notification::make()->title("$count conta(s) conciliada(s)")->success()->send();
                }),
            CreateAction::make()->label('Nova conta'),
        ];
    }
}
