<?php

namespace App\Filament\Admin\Resources\UserResource\Pages;

use App\Filament\Admin\Resources\UserResource;
use pxlrbt\FilamentActivityLog\Pages\ListActivitiesByCauser;

class ListUserActivities extends ListActivitiesByCauser
{
    protected static string $resource = UserResource::class;

    /**
     * Authentication and other subjectless activities are valid causer events.
     * The base page's view calls this with the nullable subject_type column.
     */
    public function getSubjectResource(?string $subjectType): ?string
    {
        if ($subjectType === null) {
            return null;
        }

        return parent::getSubjectResource($subjectType);
    }
}
