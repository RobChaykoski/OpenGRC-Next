<?php

namespace App\Filament\Resources\DataFlowResource\Pages;

use App\Filament\Resources\DataFlowResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewDataFlow extends ViewRecord
{
    protected static string $resource = DataFlowResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
            DeleteAction::make(),
        ];
    }
}
