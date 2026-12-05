<?php

namespace App\Filament\Resources\PolicyResource\Pages;

use App\Filament\Resources\PolicyAcknowledgementResource;
use App\Filament\Resources\PolicyResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPolicies extends ListRecords
{
    protected static string $resource = PolicyResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
            Action::make('acknowledgement_coverage')
                ->label('Acknowledgement coverage')
                ->icon('heroicon-o-check-badge')
                ->color('gray')
                ->url(PolicyAcknowledgementResource::getUrl()),
        ];
    }
}
