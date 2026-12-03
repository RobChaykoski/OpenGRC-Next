<?php

namespace App\Filament\Resources\DataFlowResource\Pages;

use App\Filament\Resources\DataFlowResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListDataFlows extends ListRecords
{
    protected static string $resource = DataFlowResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
