<?php

use App\Models\Applications;
use App\Models\CandidateDocuments;
use App\Models\Candidates;
use App\Models\JobVacancies;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

test('ingest application API creates candidate, document, application, and accepts source parameter', function () {
    Storage::fake('public');
    Http::fake([
        'https://example.com/test-cv.pdf' => Http::response('dummy pdf content', 200),
    ]);

    $user = User::factory()->create();
    $vacancy = JobVacancies::factory()->create();

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/applications/ingest', [
            'job_vacancy_id' => $vacancy->id,
            'candidate_name' => 'Budi Santoso',
            'candidate_email' => 'budi.ingest@example.com',
            'candidate_phone' => '08123456789',
            'cv_url' => 'https://example.com/test-cv.pdf',
            'source' => 'LinkedIn',
        ]);

    $response->assertStatus(201);
    $response->assertJsonStructure(['message', 'application_id']);

    $candidate = Candidates::where('email', 'budi.ingest@example.com')->first();
    expect($candidate)->not->toBeNull();
    expect($candidate->name)->toBe('Budi Santoso');

    $application = Applications::where('candidate_id', $candidate->id)->first();
    expect($application)->not->toBeNull();
    expect($application->source)->toBe('LinkedIn');
    expect($application->job_vacant_id)->toBe($vacancy->id);

    $document = CandidateDocuments::where('candidate_id', $candidate->id)->first();
    expect($document)->not->toBeNull();
});

test('ingest application API returns 401 unauthenticated without redirecting to missing route login', function () {
    $response = $this->post('/api/v1/applications/ingest');
    $response->assertStatus(401);
});

test('ingest application API handles zapier multipart bundled data and aliases', function () {
    $user = User::factory()->create();
    $vacancy = JobVacancies::factory()->create();

    $response = $this->actingAs($user, 'sanctum')
        ->post('/api/v1/applications/ingest', [
            'data' => json_encode([
                'name' => 'Daniella Akira Novena Adi',
                'candidate_email' => 'daniellaakira2@gmail.com',
                'phone' => '62 81329039501',
                'job_vacancy_id' => $vacancy->id,
                'source' => 'Jobstreet',
            ]),
        ]);

    $response->assertStatus(201);
    $candidate = Candidates::where('email', 'daniellaakira2@gmail.com')->first();
    expect($candidate)->not->toBeNull();
    expect($candidate->name)->toBe('Daniella Akira Novena Adi');
});

test('ingest application API unpacks zip archive and extracts pdf only when multiple attachments exist', function () {
    Storage::fake('public');
    Storage::fake('local');

    $zipTemp = tempnam(sys_get_temp_dir(), 'test_zip_');
    $zip = new ZipArchive;
    $zip->open($zipTemp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('company_logo.png', 'fake image bytes');
    $zip->addFromString('Daniella_CV.pdf', 'fake pdf content for cv');
    $zip->close();
    $zipContent = file_get_contents($zipTemp);
    @unlink($zipTemp);

    Http::fake([
        'https://example.com/attachments.zip' => Http::response($zipContent, 200),
    ]);

    $user = User::factory()->create();
    $vacancy = JobVacancies::factory()->create();

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/applications/ingest', [
            'job_vacancy_id' => $vacancy->id,
            'candidate_name' => 'Testing Zip User',
            'candidate_email' => 'zipuser@example.com',
            'cv_url' => 'https://example.com/attachments.zip',
            'source' => 'JobStreet',
        ]);

    $response->assertStatus(201);

    $candidate = Candidates::where('email', 'zipuser@example.com')->first();
    expect($candidate)->not->toBeNull();

    $doc = CandidateDocuments::where('candidate_id', $candidate->id)->first();
    expect($doc)->not->toBeNull();
    expect($doc->filename)->toBe('Daniella_CV.pdf');
    expect($doc->file_path)->toEndWith('.pdf');
});

test('ingest application API matches job_title to existing vacancy dynamically', function () {
    $user = User::factory()->create();
    $vacancy = JobVacancies::factory()->create([
        'title' => 'Ecommerce Specialist',
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/applications/ingest', [
            'job_title' => 'E-Commerce Specialist',
            'candidate_name' => 'Fulan bin Fulan',
            'candidate_email' => 'fulan.dynamic@example.com',
        ]);

    $response->assertStatus(201);

    $candidate = Candidates::where('email', 'fulan.dynamic@example.com')->first();
    expect($candidate)->not->toBeNull();

    $application = Applications::where('candidate_id', $candidate->id)->first();
    expect($application)->not->toBeNull();
    expect($application->job_vacant_id)->toBe($vacancy->id);
});

test('ingest application API sets job_vacant_id to null when job_title is not found in database', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/applications/ingest', [
            'job_title' => 'Posisi Tidak Dikenal 12345',
            'candidate_name' => 'Unmatched Candidate',
            'candidate_email' => 'unmatched@example.com',
        ]);

    $response->assertStatus(201);

    $candidate = Candidates::where('email', 'unmatched@example.com')->first();
    expect($candidate)->not->toBeNull();

    $application = Applications::where('candidate_id', $candidate->id)->first();
    expect($application)->not->toBeNull();
    expect($application->job_vacant_id)->toBeNull();
});

test('ingest application API accepts attachment parameter as uploaded file and strips SEEK suffix', function () {
    Storage::fake('public');
    Storage::fake('local');

    $user = User::factory()->create();
    $vacancy = JobVacancies::factory()->create();
    $file = UploadedFile::fake()->create('resume.pdf', 200, 'application/pdf');

    $response = $this->actingAs($user, 'sanctum')
        ->post('/api/v1/applications/ingest', [
            'candidate_name' => 'Ali Masri melalui SEEK',
            'candidate_email' => 'alimasri.real@gmail.com',
            'job_vacancy_id' => $vacancy->id,
            'attachment' => $file,
        ]);

    $response->assertStatus(201);
    $candidate = Candidates::where('email', 'alimasri.real@gmail.com')->first();
    expect($candidate)->not->toBeNull();
    expect($candidate->name)->toBe('Ali Masri');

    $doc = CandidateDocuments::where('candidate_id', $candidate->id)->first();
    expect($doc)->not->toBeNull();
    expect($doc->filename)->toEndWith('.pdf');
});

test('ingest application API rejects bot email noreply@employer.seek.com with clear message', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/applications/ingest', [
            'candidate_name' => 'Ali Masri',
            'candidate_email' => 'noreply@employer.seek.com',
            'job_title' => 'Ecommerce Specialist',
        ]);

    $response->assertStatus(422);
    $response->assertJsonValidationErrors(['candidate_email']);
});

test('ingest application API selects CV file from multi-file ZIP payload instead of cover letter', function () {
    Storage::fake('public');
    Storage::fake('local');

    $zipPath = tempnam(sys_get_temp_dir(), 'api_multi_zip_');
    $zip = new ZipArchive;
    $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('01_Cover_Letter.pdf', '%PDF-1.4 cover letter');
    $zip->addFromString('02_CV_Sari_Wulandari.pdf', '%PDF-1.4 sari cv');
    $zip->close();
    $zipBytes = (string) file_get_contents($zipPath);
    @unlink($zipPath);

    Http::fake([
        'https://example.com/bundle.zip' => Http::response($zipBytes, 200),
    ]);

    $user = User::factory()->create();
    $vacancy = JobVacancies::factory()->create();

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/applications/ingest', [
            'job_vacancy_id' => $vacancy->id,
            'candidate_name' => 'Sari Wulandari',
            'candidate_email' => 'sari.wulandari@example.com',
            'cv_url' => 'https://example.com/bundle.zip',
            'source' => 'Jobstreet',
        ]);

    $response->assertStatus(201);
    $candidate = Candidates::where('email', 'sari.wulandari@example.com')->first();
    expect($candidate)->not->toBeNull();
    $doc = CandidateDocuments::where('candidate_id', $candidate->id)->first();
    expect($doc?->filename)->toBe('02_CV_Sari_Wulandari.pdf');
});
