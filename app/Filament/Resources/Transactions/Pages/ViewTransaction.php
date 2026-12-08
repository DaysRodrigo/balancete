<?php

namespace App\Filament\Resources\Transactions\Pages;

use App\Filament\Resources\Transactions\TransactionResource;
use Filament\Resources\Pages\ViewRecord;

/** Where the ids cited by the chat lead: a wrong category can be fixed right here. */
class ViewTransaction extends ViewRecord
{
    protected static string $resource = TransactionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            TransactionResource::confirmAction(),
            TransactionResource::correctAction(),
        ];
    }
}
