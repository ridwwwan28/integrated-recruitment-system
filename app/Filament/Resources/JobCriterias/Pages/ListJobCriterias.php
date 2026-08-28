<?php

namespace App\Filament\Resources\JobCriterias\Pages;

use App\Filament\Resources\JobCriterias\JobCriteriasResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListJobCriterias extends ListRecords
{
    protected static string $resource = JobCriteriasResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
