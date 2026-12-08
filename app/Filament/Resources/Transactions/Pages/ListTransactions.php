<?php

namespace App\Filament\Resources\Transactions\Pages;

use App\Filament\Resources\Transactions\TransactionResource;
use App\Models\Transaction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListTransactions extends ListRecords
{
    protected static string $resource = TransactionResource::class;

    public function getTabs(): array
    {
        return [
            'review' => Tab::make(__('Review'))
                ->badge(fn () => Transaction::needsReview()->count())
                ->modifyQueryUsing(fn (Builder $query) => $query->needsReview()),
            'all' => Tab::make(__('All')),
        ];
    }
}
