<?php

namespace App\Filament\Resources\JobCriterias;

use App\Filament\Resources\JobCriterias\Pages\CreateJobCriterias;
use App\Filament\Resources\JobCriterias\Pages\EditJobCriterias;
use App\Filament\Resources\JobCriterias\Pages\ListJobCriterias;
use App\Filament\Resources\JobCriterias\Schemas\JobCriteriasForm;
use App\Filament\Resources\JobCriterias\Tables\JobCriteriasTable;
use App\Models\JobCriterias;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

class JobCriteriasResource extends Resource
{
    protected static ?string $model = JobCriterias::class;

    protected static bool $shouldRegisterNavigation = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    public static function form(Schema $schema): Schema
    {
        return JobCriteriasForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return JobCriteriasTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListJobCriterias::route('/'),
            'create' => CreateJobCriterias::route('/create'),
            'edit' => EditJobCriterias::route('/{record}/edit'),
        ];
    }
}
