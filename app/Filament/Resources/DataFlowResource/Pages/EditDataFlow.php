<?php

namespace App\Filament\Resources\DataFlowResource\Pages;

use App\Filament\Resources\DataFlowResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditDataFlow extends EditRecord
{
    protected static string $resource = DataFlowResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
