<?php

namespace App\Filament\Resources\RiskResource\Pages;

use App\Filament\Resources\RiskResource;
use pxlrbt\FilamentActivityLog\Pages\ListActivitiesBySubject;

class ListRiskActivities extends ListActivitiesBySubject
{
    protected static string $resource = RiskResource::class;
}
