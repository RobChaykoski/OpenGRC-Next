<?php

namespace App\Filament\Resources\DataAssetResource\Pages;

use App\Filament\Resources\DataAssetResource;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditDataAsset extends EditRecord
{
    protected static string $resource = DataAssetResource::class;

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
