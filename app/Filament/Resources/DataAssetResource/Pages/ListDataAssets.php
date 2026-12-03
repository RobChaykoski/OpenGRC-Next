<?php

namespace App\Filament\Resources\DataAssetResource\Pages;

use App\Filament\Resources\DataAssetResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListDataAssets extends ListRecords
{
    protected static string $resource = DataAssetResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
