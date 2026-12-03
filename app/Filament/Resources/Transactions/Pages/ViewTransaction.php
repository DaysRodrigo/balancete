<?php

namespace App\Filament\Resources\Transactions\Pages;

use App\Filament\Resources\Transactions\TransactionResource;
use Filament\Resources\Pages\ViewRecord;

/** Read-only: where the ids cited by the chat lead. */
class ViewTransaction extends ViewRecord
{
    protected static string $resource = TransactionResource::class;
}
