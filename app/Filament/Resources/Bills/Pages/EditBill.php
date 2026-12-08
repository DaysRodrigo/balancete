<?php

namespace App\Filament\Resources\Bills\Pages;

use App\Filament\Resources\Bills\BillResource;
use App\Models\Bill;
use Filament\Resources\Pages\EditRecord;

/** Only open bills: a paid one is tied to its reconciliation. */
class EditBill extends EditRecord
{
    protected static string $resource = BillResource::class;

    protected function authorizeAccess(): void
    {
        parent::authorizeAccess();

        /** @var Bill $bill */
        $bill = $this->getRecord();
        abort_unless($bill->status === 'open', 403);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
