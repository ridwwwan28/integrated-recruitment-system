<?php

use App\Models\Applications;
use App\Models\JobVacancies;
use App\Models\User;
use App\Services\ImapIngestionService;
use App\Services\JobVacancyResolutionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

test('JobVacancyResolutionService matches typos, connectors, abbreviations, and partial role names accurately', function () {
    $comben = JobVacancies::factory()->create(['title' => 'Compensation & Benefit', 'is_active' => true]);
    $digMar = JobVacancies::factory()->create(['title' => 'Digital Marketing & Communication Lead (Supervisor)', 'is_active' => true]);
    $socmed = JobVacancies::factory()->create(['title' => 'Social Media & Community Specialist', 'is_active' => true]);
    $meBandung = JobVacancies::factory()->create(['title' => 'Marketing Executive - (Bandung)', 'is_active' => true]);
    JobVacancies::factory()->create(['title' => 'Ecommerce Specialist', 'is_active' => true]);
    JobVacancies::factory()->create(['title' => 'IT Development', 'is_active' => true]);

    $service = app(JobVacancyResolutionService::class);

    // Typo ringan & kata penghubung and/&
    expect($service->resolve('Compesation & Benefit'))->toBe($comben->id)
        ->and($service->resolve('Compentation and Benefit'))->toBe($comben->id)
        ->and($service->resolve('Compensation and Benefit'))->toBe($comben->id)
        ->and($service->resolve('Digital Marketing SPV'))->toBe($digMar->id)
        ->and($service->resolve('Social Media Specialist'))->toBe($socmed->id)
        ->and($service->resolve('ME - Bandung'))->toBe($meBandung->id)
        ->and($service->resolve('ME - (Bandung)'))->toBe($meBandung->id)
        ->and($service->resolve('ME_BANDUNG'))->toBe($meBandung->id)
        ->and($service->resolve('Marketing Executive - Ethical (Bandung)'))->toBe($meBandung->id);
});

test('JobVacancyResolutionService rejects unrelated positions and avoids short substring false positives', function () {
    JobVacancies::factory()->create(['title' => 'Ecommerce Specialist', 'is_active' => true]);
    JobVacancies::factory()->create(['title' => 'IT Development', 'is_active' => true]);
    JobVacancies::factory()->create(['title' => 'Tax & Accounting Intern', 'is_active' => true]);
    JobVacancies::factory()->create(['title' => 'Accounting Staff', 'is_active' => true]);
    JobVacancies::factory()->create(['title' => 'Sales Officer (Jakarta)', 'is_active' => true]);
    JobVacancies::factory()->create(['title' => 'Marketing Executive - (Bandung)', 'is_active' => false]);

    $service = app(JobVacancyResolutionService::class);

    // "ME" tidak boleh dianggap substring "ecommerce" atau "development"; lowongan Bandung non-aktif tidak boleh cocok
    expect($service->resolve('ME - Bandung'))->toBe(0)
        ->and($service->resolve('Sales Horeka - Medan'))->toBe(0)
        ->and($service->resolve('Staff General Admin Operation Intern'))->toBe(0)
        ->and($service->resolve('Posisi Admin'))->toBe(0)
        ->and($service->resolve('Astronaut Captain'))->toBe(0)
        ->and($service->resolve(''))->toBe(0)
        ->and($service->resolve(null))->toBe(0);
});

test('JobVacancyResolutionService enforces city mismatch and ambiguity rules', function () {
    $meBandung = JobVacancies::factory()->create(['title' => 'Marketing Executive - (Bandung)', 'is_active' => true]);
    $medRepJakarta = JobVacancies::factory()->create(['title' => 'Sales Farmasi / Medical Representative (Jakarta)', 'is_active' => true]);
    $medRepTegal = JobVacancies::factory()->create(['title' => 'Sales Farmasi / Medical Representative (Tegal)', 'is_active' => true]);

    $service = app(JobVacancyResolutionService::class);

    // Kota berbeda harus ditolak (0)
    expect($service->resolve('Marketing Executive _Jakarta'))->toBe(0);

    // Tanpa kota pada role unik tetap cocok
    expect($service->resolve('Marketing Executive'))->toBe($meBandung->id);

    // Tanpa kota pada role yang memiliki beberapa lowongan aktif beda kota tidak boleh asal pilih (0)
    expect($service->resolve('Sales Farmasi / Medical Representative'))->toBe(0);

    // Menyebut kota spesifik memilih lowongan kota tersebut
    expect($service->resolve('Medical Representative (Jakarta)'))->toBe($medRepJakarta->id)
        ->and($service->resolve('Sales Farmasi - Tegal'))->toBe($medRepTegal->id);
});

test('ImapIngestionService decodes MIME subjects and handles underscore and city subject formats', function () {
    $digMar = JobVacancies::factory()->create(['title' => 'Digital Marketing & Communication Lead (Supervisor)', 'is_active' => true]);
    $meBandung = JobVacancies::factory()->create(['title' => 'Marketing Executive - (Bandung)', 'is_active' => true]);
    $comben = JobVacancies::factory()->create(['title' => 'Compensation & Benefit', 'is_active' => true]);

    $imapService = app(ImapIngestionService::class);

    $extractedSpv = $imapService->extractJobTitleAndCandidateNameFromSubject('Lamaran Digital Marketing SPV_Novenda');
    expect($extractedSpv['job_title'])->toBe('Digital Marketing SPV')
        ->and($extractedSpv['candidate_name'])->toBe('Novenda')
        ->and($imapService->resolveJobVacancy($extractedSpv['job_title']))->toBe($digMar->id);

    $extractedMe = $imapService->extractJobTitleAndCandidateNameFromSubject('ME_BANDUNG');
    expect($extractedMe['job_title'])->toBe('ME_BANDUNG')
        ->and($extractedMe['candidate_name'])->toBeNull()
        ->and($imapService->resolveJobVacancy($extractedMe['job_title']))->toBe($meBandung->id);

    $extractedMismatchCity = $imapService->extractJobTitleAndCandidateNameFromSubject('Marketing Executive _Jakarta');
    expect($extractedMismatchCity['job_title'])->toBe('Marketing Executive _Jakarta')
        ->and($extractedMismatchCity['candidate_name'])->toBeNull()
        ->and($imapService->resolveJobVacancy($extractedMismatchCity['job_title']))->toBe(0);

    $mimeSubject = '=?UTF-8?Q?Lamaran_Compesation_=26_Benefit?= - Budi';
    $extractedMime = $imapService->extractJobTitleAndCandidateNameFromSubject($mimeSubject);
    expect($extractedMime['job_title'])->toBe('Compesation & Benefit')
        ->and($extractedMime['candidate_name'])->toBe('Budi')
        ->and($imapService->resolveJobVacancy($extractedMime['job_title']))->toBe($comben->id);
});

test('JobPortalIngestionController uses smart matching for job_title and returns null when mismatched', function () {
    Storage::fake('public');
    Queue::fake();
    Http::fake([
        'https://example.com/cv.pdf' => Http::response('%PDF-1.4 dummy pdf', 200),
    ]);

    $user = User::factory()->create();
    $comben = JobVacancies::factory()->create(['title' => 'Compensation & Benefit', 'is_active' => true]);
    JobVacancies::factory()->create(['title' => 'Marketing Executive - (Bandung)', 'is_active' => true]);

    $matchedResponse = $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/applications/ingest', [
            'job_title' => 'Compentation and Benefit',
            'candidate_name' => 'Rina Kartika',
            'candidate_email' => 'rina.kartika@example.com',
            'cv_url' => 'https://example.com/cv.pdf',
            'source' => 'Jobstreet',
        ]);

    $matchedResponse->assertStatus(201);
    $matchedApp = Applications::find($matchedResponse->json('application_id'));
    expect($matchedApp?->job_vacant_id)->toBe($comben->id);

    $mismatchedResponse = $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/applications/ingest', [
            'job_title' => 'Marketing Executive _Jakarta',
            'candidate_name' => 'Doni Pratama',
            'candidate_email' => 'doni.pratama@example.com',
            'cv_url' => 'https://example.com/cv.pdf',
            'source' => 'LinkedIn',
        ]);

    $mismatchedResponse->assertStatus(201);
    $mismatchedApp = Applications::find($mismatchedResponse->json('application_id'));
    expect($mismatchedApp?->job_vacant_id)->toBeNull();
});
