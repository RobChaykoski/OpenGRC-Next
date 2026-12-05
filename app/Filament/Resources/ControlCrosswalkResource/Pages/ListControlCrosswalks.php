<?php

namespace App\Filament\Resources\ControlCrosswalkResource\Pages;

use App\Filament\Pages\CrosswalkReport;
use App\Filament\Resources\ControlCrosswalkResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListControlCrosswalks extends ListRecords
{
    protected static string $resource = ControlCrosswalkResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
            Action::make('mapping_coverage')
                ->label('Mapping coverage')
                ->icon('heroicon-o-arrows-right-left')
                ->color('gray')
                ->url(CrosswalkReport::getUrl()),
        ];
    }
}
