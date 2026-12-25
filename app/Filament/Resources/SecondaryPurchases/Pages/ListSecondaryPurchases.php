<?php

namespace App\Filament\Resources\SecondaryPurchases\Pages;

use App\Filament\Resources\SecondaryPurchases\SecondaryPurchaseResource;
use App\Filament\Resources\SecondarySales\SecondarySaleResource;
use Filament\Resources\Pages\ListRecords;

class ListSecondaryPurchases extends ListRecords
{
    protected static string $resource = SecondaryPurchaseResource::class;

    protected function getHeaderActions(): array
    {
        return [SecondaryPurchaseResource::recordAction(), SecondarySaleResource::resetAction()];
    }
}
