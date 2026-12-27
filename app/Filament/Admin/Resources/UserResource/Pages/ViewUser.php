<?php

namespace App\Filament\Admin\Resources\UserResource\Pages;

use App\Filament\Admin\Resources\UserResource;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewUser extends ViewRecord
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('activities')
                ->label(__('navigation.resources.activity_log'))
                ->icon('heroicon-o-clock')
                ->url(fn (User $record): string => UserResource::getUrl('activities', ['record' => $record])),
            EditAction::make(),
        ];
    }
}
