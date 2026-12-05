<?php

namespace App\Filament\Resources\DataAssetResource\Pages;

use App\Filament\Pages\DataMap;
use App\Filament\Resources\DataAssetResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListDataAssets extends ListRecords
{
    protected static string $resource = DataAssetResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
            Action::make('data_map')
                ->label('Data map')
                ->icon('heroicon-o-share')
                ->color('gray')
                ->url(DataMap::getUrl()),
        ];
    }
}
