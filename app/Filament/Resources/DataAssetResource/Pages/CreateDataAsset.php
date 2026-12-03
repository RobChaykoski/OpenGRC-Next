<?php

namespace App\Filament\Resources\DataAssetResource\Pages;

use App\Filament\Resources\DataAssetResource;
use Filament\Resources\Pages\CreateRecord;

class CreateDataAsset extends CreateRecord
{
    protected static string $resource = DataAssetResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['created_by'] = auth()->id();

        return $data;
    }
}
