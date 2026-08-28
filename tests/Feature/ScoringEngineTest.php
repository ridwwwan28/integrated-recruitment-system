<?php

use App\Models\ApplicationHistories;
use App\Models\Applications;
use App\Models\CandidateDocuments;
use App\Models\Candidates;
use App\Models\JobCriterias;
use App\Models\JobVacancies;
use App\Models\Skills;
use App\Services\CvParserService;
use App\Services\ScoringEngineService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

test('CvParserService correctly extracts skills from text', function () {
    $skillPhp = Skills::factory()->create(['name' => 'PHP']);
    $skillLaravel = Skills::factory()->create(['name' => 'Laravel']);

    $candidate = Candidates::factory()->create(['name' => 'John Doe']);
    $vacancy = JobVacancies::factory()->create();
    $application = Applications::factory()->create([
        'candidate_id' => $candidate->id,
        'job_vacant_id' => $vacancy->id,
    ]);

    $parser = new CvParserService;
    $extracted = $parser->parseAndExtractSkills($application, 'Saya berpengalaman dalam PHP dan Laravel selama 5 tahun.');

    expect($extracted)->toContain('PHP')
        ->toContain('Laravel');

    expect($candidate->skills()->count())->toBe(2);
});

test('CvParserService extracts skills from CandidateDocuments file', function () {
    Storage::fake('local');

    $skillDocker = Skills::factory()->create(['name' => 'Docker']);

    $candidate = Candidates::factory()->create(['name' => 'Jane Doe']);
    $vacancy = JobVacancies::factory()->create();
    $application = Applications::factory()->create([
        'candidate_id' => $candidate->id,
        'job_vacant_id' => $vacancy->id,
    ]);

    $filePath = 'cvs/jane_cv.txt';
    Storage::put($filePath, 'Ahli dalam Docker dan CI/CD pipeline.');

    CandidateDocuments::create([
        'candidate_id' => $candidate->id,
        'type' => 'cv',
        'filename' => 'jane_cv.txt',
        'file_path' => $filePath,
    ]);

    $parser = new CvParserService;
    $extracted = $parser->parseAndExtractSkills($application);

    expect($extracted)->toContain('Docker');
    expect($candidate->skills()->count())->toBe(1);
});

test('ScoringEngineService evaluates candidate and records score details', function () {
    $candidate = Candidates::factory()->create();
    $vacancy = JobVacancies::factory()->create();

    $criteria1 = JobCriterias::factory()->create([
        'job_vacancy_id' => $vacancy->id,
        'criteria' => 'Menguasai PHP',
        'point' => 50,
        'required' => true,
    ]);

    $criteria2 = JobCriterias::factory()->create([
        'job_vacancy_id' => $vacancy->id,
        'criteria' => 'Menguasai Laravel',
        'point' => 50,
        'required' => false,
    ]);

    $application = Applications::factory()->create([
        'candidate_id' => $candidate->id,
        'job_vacant_id' => $vacancy->id,
    ]);

    $skillPhp = Skills::factory()->create(['name' => 'PHP']);
    $candidate->skills()->create(['skill_id' => $skillPhp->id, 'year_experience' => 3]);

    $scoringEngine = new ScoringEngineService;
    $score = $scoringEngine->evaluateAndScore($application);

    expect($score)->not->toBeNull();
    expect($score->max_scores)->toBe(100);
    expect($score->details()->count())->toBe(2);
});

test('ApplicationsObserver logs history on creation and status update', function () {
    $candidate = Candidates::factory()->create();
    $vacancy = JobVacancies::factory()->create();

    $application = Applications::create([
        'candidate_id' => $candidate->id,
        'job_vacant_id' => $vacancy->id,
        'status' => 'applied',
    ]);

    expect(ApplicationHistories::where('application_id', $application->id)->count())->toBeGreaterThanOrEqual(1);

    $application->update(['status' => 'interview']);

    expect(ApplicationHistories::where('application_id', $application->id)->where('status', 'interview')->exists())->toBeTrue();
});
