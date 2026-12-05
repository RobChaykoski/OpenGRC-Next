<?php

namespace App\Filament\Resources\PracticeResource\Pages;

use App\Filament\Resources\PracticeResource;
use App\Models\Practice;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditPractice extends EditRecord
{
    protected static string $resource = PracticeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            PracticeResource::publishAction(),
            PracticeResource::unpublishAction(),
            DeleteAction::make()
                ->visible(fn (Practice $record): bool => $record->isDeletable()),
        ];
    }
}
