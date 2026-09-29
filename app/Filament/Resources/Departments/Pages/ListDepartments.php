<?php

namespace App\Filament\Resources\Departments\Pages;

use App\Filament\Resources\Departments\DepartmentResource;
use App\Models\User;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Auth;

class ListDepartments extends ListRecords
{
    protected static string $resource = DepartmentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Buat Departemen')
                ->modalWidth(Width::FiveExtraLarge)
                ->mutateFormDataUsing(function (array $data): array {
                    $data['created_by'] = Auth::id() ?? $data['created_by'] ?? User::first()?->id ?? 1;

                    return $data;
                }),
        ];
    }
}
