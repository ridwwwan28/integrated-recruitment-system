<?php

namespace App\Filament\Resources\JobVacancies;

use App\Filament\Resources\JobVacancies\Pages\CreateJobVacancies;
use App\Filament\Resources\JobVacancies\Pages\EditJobVacancies;
use App\Filament\Resources\JobVacancies\Pages\ListJobVacancies;
use App\Filament\Resources\JobVacancies\RelationManagers\CriteriasRelationManager;
use App\Filament\Resources\JobVacancies\Schemas\JobVacanciesForm;
use App\Filament\Resources\JobVacancies\Tables\JobVacanciesTable;
use App\Models\JobVacancies;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

class JobVacanciesResource extends Resource
{
    protected static ?string $model = JobVacancies::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBriefcase;

    protected static ?string $recordTitleAttribute = 'title';

    protected static ?string $navigationLabel = 'Lowongan Pekerjaan';

    protected static ?string $modelLabel = 'Lowongan Pekerjaan';

    protected static ?string $pluralModelLabel = 'Lowongan Pekerjaan';

    public static function form(Schema $schema): Schema
    {
        return JobVacanciesForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return JobVacanciesTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            CriteriasRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListJobVacancies::route('/'),
            'create' => CreateJobVacancies::route('/create'),
            'edit' => EditJobVacancies::route('/{record}/edit'),
        ];
    }
}
