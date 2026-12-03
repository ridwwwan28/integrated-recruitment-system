<?php

namespace App\Filament\Resources\Candidates;

use App\Filament\Resources\Candidates\Pages\CreateCandidates;
use App\Filament\Resources\Candidates\Pages\EditCandidates;
use App\Filament\Resources\Candidates\Pages\ListCandidates;
use App\Filament\Resources\Candidates\Schemas\CandidatesForm;
use App\Filament\Resources\Candidates\Tables\CandidatesTable;
use App\Models\Candidates;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

class CandidatesResource extends Resource
{
    protected static ?string $model = Candidates::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUser;

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?string $navigationLabel = 'Kandidat';

    protected static ?string $modelLabel = 'Kandidat';

    protected static ?string $pluralModelLabel = 'Kandidat';

    public static function form(Schema $schema): Schema
    {
        return CandidatesForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CandidatesTable::configure($table);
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
            'index' => ListCandidates::route('/'),
            'create' => CreateCandidates::route('/create'),
            'edit' => EditCandidates::route('/{record}/edit'),
        ];
    }
}
