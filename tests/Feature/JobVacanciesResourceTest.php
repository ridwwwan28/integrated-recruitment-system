<?php

use App\Filament\Resources\JobVacancies\Pages\CreateJobVacancies;
use App\Filament\Resources\JobVacancies\Pages\EditJobVacancies;
use App\Filament\Resources\JobVacancies\Pages\ListJobVacancies;
use App\Filament\Resources\JobVacancies\RelationManagers\CriteriasRelationManager;
use App\Filament\Widgets\DashboardStats;
use App\Filament\Widgets\MyDashboard;
use App\Models\Applications;
use App\Models\ApplicationScores;
use App\Models\Candidates;
use App\Models\Departments;
use App\Models\JobCriterias;
use App\Models\JobVacancies;
use App\Models\User;
use App\Services\ImapIngestionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('job vacancies default to active and active scope filters inactive vacancies', function () {
    $department = Departments::factory()->create();

    $activeVacancy = JobVacancies::create([
        'title' => 'Backend Developer',
        'department_id' => $department->id,
    ]);
    $activeVacancy->refresh();

    $inactiveVacancy = JobVacancies::factory()->inactive()->create([
        'title' => 'Closed Position',
        'department_id' => $department->id,
    ]);

    expect($activeVacancy->is_active)->toBeTrue();
    expect($inactiveVacancy->is_active)->toBeFalse();
    expect(JobVacancies::active()->pluck('id')->all())->toBe([$activeVacancy->id]);
});

test('user can list, filter, and toggle job vacancy status on ListJobVacancies page', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $activeVacancy = JobVacancies::factory()->create(['title' => 'Lowongan Aktif']);
    $inactiveVacancy = JobVacancies::factory()->inactive()->create(['title' => 'Lowongan Ditutup']);

    Livewire::test(ListJobVacancies::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$activeVacancy, $inactiveVacancy])
        ->assertSee('Lowongan Pekerjaan')
        ->assertSee('Tambah Lowongan')
        ->filterTable('is_active', true)
        ->assertCanSeeTableRecords([$activeVacancy])
        ->assertCanNotSeeTableRecords([$inactiveVacancy])
        ->filterTable('is_active', false)
        ->assertCanSeeTableRecords([$inactiveVacancy])
        ->assertCanNotSeeTableRecords([$activeVacancy])
        ->resetTableFilters()
        ->callTableAction('toggle_status', $activeVacancy);

    expect($activeVacancy->fresh()->is_active)->toBeFalse();

    Livewire::test(ListJobVacancies::class)
        ->callTableAction('toggle_status', $activeVacancy->fresh());

    expect($activeVacancy->fresh()->is_active)->toBeTrue();
});

test('user can create and edit job vacancy status in Indonesian form', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $department = Departments::factory()->create(['name' => 'Teknologi Informasi']);

    Livewire::test(CreateJobVacancies::class)
        ->assertSuccessful()
        ->assertSee('Posisi')
        ->assertSee('Departemen')
        ->assertSee('Status Lowongan Aktif')
        ->fillForm([
            'title' => 'UI/UX Designer',
            'department_id' => $department->id,
            'is_active' => false,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $vacancy = JobVacancies::where('title', 'UI/UX Designer')->first();
    expect($vacancy)->not->toBeNull();
    expect($vacancy->is_active)->toBeFalse();

    Livewire::test(EditJobVacancies::class, ['record' => $vacancy->getRouteKey()])
        ->assertSuccessful()
        ->fillForm([
            'is_active' => true,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($vacancy->fresh()->is_active)->toBeTrue();
});

test('criterias relation manager hides associate and dissociate buttons and uses Indonesian labels', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $vacancy = JobVacancies::factory()->create(['title' => 'Product Executive']);
    $criteria = JobCriterias::factory()->create([
        'job_vacancy_id' => $vacancy->id,
        'criteria' => 'Minimal S1 Marketing',
        'point' => 40,
        'required' => true,
    ]);

    Livewire::test(CriteriasRelationManager::class, [
        'ownerRecord' => $vacancy,
        'pageClass' => EditJobVacancies::class,
    ])
        ->assertSuccessful()
        ->assertSee('Kriteria Penilaian')
        ->assertSee('Tambah Kriteria')
        ->assertTableActionDoesNotExist('associate')
        ->assertTableActionDoesNotExist('dissociate', record: $criteria)
        ->assertTableBulkActionDoesNotExist('dissociate')
        ->callTableAction('create', data: [
            'criteria' => 'Menguasai Excel',
            'point' => 30,
            'required' => false,
        ])
        ->assertHasNoTableActionErrors();

    expect($vacancy->criterias()->where('criteria', 'Menguasai Excel')->exists())->toBeTrue();
});

test('dashboard stats only counts active job vacancies', function () {
    JobVacancies::factory()->count(2)->create();
    JobVacancies::factory()->inactive()->count(3)->create();

    Livewire::test(DashboardStats::class)
        ->assertSee('Total Lowongan Aktif')
        ->assertSee('2');
});

test('imap ingestion service ignores inactive job vacancies when resolving job title', function () {
    $active = JobVacancies::factory()->create(['title' => 'Backend Developer']);
    JobVacancies::factory()->inactive()->create(['title' => 'Legacy Staff']);

    $service = new ImapIngestionService;

    expect($service->resolveJobVacancy('Backend Developer'))->toBe($active->id);
    expect($service->resolveJobVacancy('Legacy Staff'))->toBe(0);
});

test('api ingestion controller ignores inactive job vacancies', function () {
    $user = User::factory()->create();
    $inactiveVacancy = JobVacancies::factory()->inactive()->create([
        'title' => 'Closed Sales Officer',
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/applications/ingest', [
            'job_title' => 'Closed Sales Officer',
            'candidate_name' => 'Andi Pratama',
            'candidate_email' => 'andi.pratama@example.com',
            'candidate_phone' => '081234567890',
        ]);

    $response->assertStatus(201);
    $applicationId = $response->json('application_id');
    expect(Applications::find($applicationId)?->job_vacant_id)->toBeNull();
});

test('my dashboard top 5 candidates widget only displays applicants from active job vacancies', function () {
    $activeVacancy = JobVacancies::factory()->create(['title' => 'Active Backend Dev']);
    $inactiveVacancy = JobVacancies::factory()->inactive()->create(['title' => 'Closed Marketing']);

    $activeCandidate = Candidates::factory()->create(['name' => 'Kandidat Lowongan Aktif']);
    $inactiveCandidate = Candidates::factory()->create(['name' => 'Kandidat Lowongan Ditutup']);
    $noVacancyCandidate = Candidates::factory()->create(['name' => 'Kandidat Tanpa Lowongan']);

    $activeApp = Applications::factory()->create([
        'candidate_id' => $activeCandidate->id,
        'job_vacant_id' => $activeVacancy->id,
    ]);
    ApplicationScores::updateOrCreate(
        ['application_id' => $activeApp->id],
        ['total_scores' => 80, 'max_scores' => 100, 'percentage' => 80]
    );

    $inactiveApp = Applications::factory()->create([
        'candidate_id' => $inactiveCandidate->id,
        'job_vacant_id' => $inactiveVacancy->id,
    ]);
    ApplicationScores::updateOrCreate(
        ['application_id' => $inactiveApp->id],
        ['total_scores' => 98, 'max_scores' => 100, 'percentage' => 98]
    );

    $noVacancyApp = Applications::factory()->create([
        'candidate_id' => $noVacancyCandidate->id,
        'job_vacant_id' => null,
    ]);
    ApplicationScores::updateOrCreate(
        ['application_id' => $noVacancyApp->id],
        ['total_scores' => 95, 'max_scores' => 100, 'percentage' => 95]
    );

    Livewire::test(MyDashboard::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$activeApp])
        ->assertCanNotSeeTableRecords([$inactiveApp, $noVacancyApp]);
});
