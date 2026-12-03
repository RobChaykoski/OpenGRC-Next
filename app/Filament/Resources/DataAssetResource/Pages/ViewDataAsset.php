<?php

namespace App\Filament\Resources\DataAssetResource\Pages;

use App\Filament\Resources\DataAssetResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewDataAsset extends ViewRecord
{
    protected static string $resource = DataAssetResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
            DeleteAction::make(),
        ];
    }
}
