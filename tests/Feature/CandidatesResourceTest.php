<?php

use App\Filament\Resources\Applications\Pages\CreateApplications;
use App\Models\Applications;
use App\Models\CandidateDocuments;
use App\Models\Candidates;
use App\Models\JobCriterias;
use App\Models\JobVacancies;
use App\Models\Skills;
use App\Services\CvParserService;
use App\Services\ScoringEngineService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

test('candidates can be created and cv document recorded', function () {
    Storage::fake('local');

    $candidate = Candidates::create([
        'name' => 'Alice Smith',
        'email' => 'alice@example.com',
        'phone' => '081122334455',
        'age' => 28,
        'location' => 'Bandung',
    ]);

    expect($candidate->exists)->toBeTrue();
    expect($candidate->name)->toBe('Alice Smith');

    $file = UploadedFile::fake()->create('alice_cv.pdf', 100, 'application/pdf');
    $path = $file->store('cvs', 'local');

    $document = CandidateDocuments::create([
        'candidate_id' => $candidate->id,
        'type' => 'cv',
        'filename' => 'alice_cv.pdf',
        'file_path' => $path,
    ]);

    expect($document->exists)->toBeTrue();
    expect($document->candidate_id)->toBe($candidate->id);
    expect(Storage::disk('local')->exists($path))->toBeTrue();
});

test('candidate qualifications can be updated and syncs with application scores', function () {
    $candidate = Candidates::factory()->create();
    $vacancy = JobVacancies::factory()->create();
    $criteria = JobCriterias::factory()->create([
        'job_vacancy_id' => $vacancy->id,
        'criteria' => 'Menguasai Python',
        'point' => 100,
        'required' => true,
    ]);

    $application = Applications::factory()->create([
        'candidate_id' => $candidate->id,
        'job_vacant_id' => $vacancy->id,
    ]);

    $scoringEngine = new ScoringEngineService;
    $initialScore = $scoringEngine->evaluateAndScore($application);
    expect($initialScore->percentage)->toBe(0.0);

    // HR adds education, experience, and skill manually
    $candidate->educations()->create([
        'degree' => 'S1',
        'major' => 'Informatika',
        'institution' => 'ITB',
    ]);

    $candidate->experiences()->create([
        'company' => 'PT Danpac Pharma',
        'position' => 'Python Developer',
        'start_date' => '2022-01',
        'end_date' => '2024-01',
    ]);

    $skillPython = Skills::factory()->create(['name' => 'Python']);
    $candidate->skills()->create([
        'skill_id' => $skillPython->id,
        'year_experience' => 3,
    ]);

    expect($candidate->educations()->count())->toBe(1);
    expect($candidate->experiences()->count())->toBe(1);
    expect($candidate->skills()->count())->toBe(1);

    // Application score automatically updated via observer
    $application->load('score');
    expect($application->score->percentage)->toBe(100.0);
});

test('application created via CreateApplications page sets default source to Direct', function () {
    $candidate = Candidates::factory()->create();
    $vacancy = JobVacancies::factory()->create();

    $page = new class extends CreateApplications
    {
        public function testMutate(array $data): array
        {
            return $this->mutateFormDataBeforeCreate($data);
        }
    };

    $mutated = $page->testMutate([
        'candidate_id' => $candidate->id,
        'job_vacant_id' => $vacancy->id,
        'status' => 'applied',
    ]);

    expect($mutated['source'])->toBe('Direct');
});

test('CvParserService sanitizeUtf8 removes surrogate pairs and invalid bytes without regex compilation error', function () {
    $parser = app(CvParserService::class);

    // 1. String normal
    $normal = 'John Doe, S.Kom. - Software Engineer';
    expect(CvParserService::sanitizeUtf8($normal))->toBe($normal);

    // 2. String dengan surrogate pair (misal: \xED\xA0\xBD\xED\xB3\xA7)
    $withSurrogates = 'PT Danpac '.hex2bin('eda0bdedb3a7').' Pharma';
    expect(CvParserService::sanitizeUtf8($withSurrogates))->toBe('PT Danpac  Pharma');

    // 3. String dengan karakter kontrol
    $withControl = "Halo\x00Dunia\x07!";
    expect(CvParserService::sanitizeUtf8($withControl))->toBe('HaloDunia!');

    // 4. Parsing full candidate data dengan CV text mengandung surrogate pair
    $candidate = Candidates::factory()->create([
        'name' => 'Test Candidate',
        'email' => 'test.surrogate@example.com',
    ]);

    $rawText = "Nama: Budi Santoso\nPerusahaan: PT Danpac ".hex2bin('eda0bdedb3a7')." Pharma\nSkill: PHP, Laravel";
    $result = $parser->parseAllCandidateData($candidate, $rawText, true);

    expect($result)->toBeArray();
    expect($result['personal_info'])->toBeArray();
});
