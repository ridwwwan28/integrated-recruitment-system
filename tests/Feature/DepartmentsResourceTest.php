<?php

use App\Filament\Resources\Departments\Pages\ListDepartments;
use App\Models\Departments;
use App\Models\JobVacancies;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('departments model has creator and job vacancies relationships', function () {
    $user = User::factory()->create();
    $department = Departments::factory()->create([
        'name' => 'Finance',
        'description' => 'Finance & Accounting',
        'created_by' => $user->id,
    ]);

    $vacancy = JobVacancies::factory()->create([
        'department_id' => $department->id,
        'title' => 'Accounting Staff',
    ]);

    expect($department->creator->id)->toBe($user->id);
    expect($department->jobVacancies)->toHaveCount(1);
    expect($department->jobVacancies->first()->id)->toBe($vacancy->id);
});

test('user can access list departments page', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    Departments::factory()->count(3)->create([
        'created_by' => $user->id,
    ]);

    Livewire::test(ListDepartments::class)
        ->assertSuccessful();
});

test('user can submit new department via modal form', function () {
    $user = User::factory()->create(['name' => 'HR Recruiter']);
    $this->actingAs($user);

    Livewire::test(ListDepartments::class)
        ->callAction('create', data: [
            'name' => 'Information Technology',
            'description' => 'IT Department handles all technical development',
        ])
        ->assertHasNoActionErrors();

    $department = Departments::where('name', 'Information Technology')->first();
    expect($department)->not->toBeNull();
    expect($department->description)->toBe('IT Department handles all technical development');
    expect($department->created_by)->toBe($user->id);
});

test('department name is required in create modal form', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test(ListDepartments::class)
        ->callAction('create', data: [
            'name' => null,
            'description' => 'Some description',
        ])
        ->assertHasActionErrors(['name' => 'required']);
});

test('user can edit department via table edit modal', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $department = Departments::factory()->create([
        'name' => 'Marketing',
        'description' => 'Original Description',
        'created_by' => $user->id,
    ]);

    Livewire::test(ListDepartments::class)
        ->callTableAction('edit', $department, data: [
            'name' => 'Digital Marketing',
            'description' => 'Updated Description',
        ])
        ->assertHasNoTableActionErrors();

    $department->refresh();
    expect($department->name)->toBe('Digital Marketing');
    expect($department->description)->toBe('Updated Description');
});
