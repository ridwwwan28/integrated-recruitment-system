<?php

namespace App\Filament\Resources\JobCriterias\Pages;

use App\Filament\Resources\JobCriterias\JobCriteriasResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditJobCriterias extends EditRecord
{
    protected static string $resource = JobCriteriasResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
