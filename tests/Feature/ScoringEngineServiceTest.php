<?php

use App\Models\Applications;
use App\Models\CandidateEducations;
use App\Models\CandidateExperiences;
use App\Models\Candidates;
use App\Models\CandidateSkills;
use App\Models\JobCriterias;
use App\Models\JobVacancies;
use App\Models\Skills;
use App\Services\ScoringEngineService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('degree hierarchy awards full points when candidate degree meets or exceeds criteria degree', function () {
    $candidate = Candidates::factory()->create();
    $vacancy = JobVacancies::factory()->create();

    $criteria = JobCriterias::factory()->create([
        'job_vacancy_id' => $vacancy->id,
        'criteria' => 'Pendidikan minimal SMA/SMK/Sederajat',
        'point' => 50,
        'required' => true,
    ]);

    // Kandidat memiliki gelar S1 (level 3 > level 1 SMA/SMK)
    CandidateEducations::create([
        'candidate_id' => $candidate->id,
        'degree' => 'S1',
        'major' => 'Teknik Informatika',
        'institution' => 'Universitas Indonesia',
    ]);

    $application = Applications::factory()->create([
        'candidate_id' => $candidate->id,
        'job_vacant_id' => $vacancy->id,
    ]);

    $scoringService = new ScoringEngineService;
    $score = $scoringService->evaluateAndScore($application);

    expect($score->total_scores)->toBe(50);
    expect($score->percentage)->toBe(100.0);

    $detail = $score->details()->where('criteria_id', $criteria->id)->first();
    expect($detail->score)->toBe(50);
});

test('major relevance matches candidate discipline with criteria synonyms', function () {
    $candidate = Candidates::factory()->create();
    $vacancy = JobVacancies::factory()->create();

    $criteria = JobCriterias::factory()->create([
        'job_vacancy_id' => $vacancy->id,
        'criteria' => 'Pendidikan minimal S1 di bidang Manajemen, Marketing, Bisnis, Komunikasi, atau bidang terkait',
        'point' => 40,
        'required' => true,
    ]);

    // Kandidat memiliki jurusan Mass Communication
    CandidateEducations::create([
        'candidate_id' => $candidate->id,
        'degree' => 'S1',
        'major' => 'Mass Communication',
        'institution' => 'Universitas Bina Nusantara',
    ]);

    $application = Applications::factory()->create([
        'candidate_id' => $candidate->id,
        'job_vacant_id' => $vacancy->id,
    ]);

    $scoringService = new ScoringEngineService;
    $score = $scoringService->evaluateAndScore($application);

    expect($score->total_scores)->toBe(40);
    expect($score->percentage)->toBe(100.0);
});

test('experience duration awards full points when duration meets required years in matching domain', function () {
    $candidate = Candidates::factory()->create();
    $vacancy = JobVacancies::factory()->create();

    $criteria = JobCriterias::factory()->create([
        'job_vacancy_id' => $vacancy->id,
        'criteria' => 'Minimal 2 tahun pengalaman di posisi E-Commerce/Marketplace',
        'point' => 50,
        'required' => true,
    ]);

    // Pengalaman 2+ tahun (2023-01 sampai Present) di bidang E-Commerce
    CandidateExperiences::create([
        'candidate_id' => $candidate->id,
        'company' => 'PT Toko Online Bersama',
        'position' => 'E-Commerce Manager',
        'start_date' => '2023-01',
        'end_date' => 'Present',
    ]);

    $application = Applications::factory()->create([
        'candidate_id' => $candidate->id,
        'job_vacant_id' => $vacancy->id,
    ]);

    $scoringService = new ScoringEngineService;
    $score = $scoringService->evaluateAndScore($application);

    expect($score->total_scores)->toBe(50);
    expect($score->percentage)->toBe(100.0);
});

test('experience duration awards proportional points when domain matches but duration is shorter', function () {
    $candidate = Candidates::factory()->create();
    $vacancy = JobVacancies::factory()->create();

    $criteria = JobCriterias::factory()->create([
        'job_vacancy_id' => $vacancy->id,
        'criteria' => 'Minimal 2 tahun pengalaman di posisi E-Commerce/Marketplace',
        'point' => 50,
        'required' => true,
    ]);

    // Pengalaman 1 tahun (2023-01 sampai 2024-01)
    CandidateExperiences::create([
        'candidate_id' => $candidate->id,
        'company' => 'PT Ritel Digital',
        'position' => 'E-Commerce Specialist',
        'start_date' => '2023-01',
        'end_date' => '2024-01',
    ]);

    $application = Applications::factory()->create([
        'candidate_id' => $candidate->id,
        'job_vacant_id' => $vacancy->id,
    ]);

    $scoringService = new ScoringEngineService;
    $score = $scoringService->evaluateAndScore($application);

    // Harus mendapatkan skor proporsional (bukan 0)
    expect($score->total_scores)->toBeGreaterThanOrEqual(30)
        ->toBeLessThanOrEqual(50);
});

test('location criteria awards full points when candidate location is within requested area', function () {
    $candidate = Candidates::factory()->create([
        'location' => 'Jakarta Barat',
    ]);
    $vacancy = JobVacancies::factory()->create();

    $criteria = JobCriterias::factory()->create([
        'job_vacancy_id' => $vacancy->id,
        'criteria' => 'Berlokasi di Jakarta',
        'point' => 30,
        'required' => true,
    ]);

    $application = Applications::factory()->create([
        'candidate_id' => $candidate->id,
        'job_vacant_id' => $vacancy->id,
    ]);

    $scoringService = new ScoringEngineService;
    $score = $scoringService->evaluateAndScore($application);

    expect($score->total_scores)->toBe(30);
    expect($score->percentage)->toBe(100.0);
});

test('technical skills criteria awards proportional score for multi-tool requirements', function () {
    $candidate = Candidates::factory()->create();
    $vacancy = JobVacancies::factory()->create();

    $criteria = JobCriterias::factory()->create([
        'job_vacancy_id' => $vacancy->id,
        'criteria' => 'Menguasai HTML5, CSS3, Javascript',
        'point' => 30,
        'required' => false,
    ]);

    $skillHtml = Skills::factory()->create(['name' => 'HTML5']);
    $skillJs = Skills::factory()->create(['name' => 'Javascript']);

    CandidateSkills::create(['candidate_id' => $candidate->id, 'skill_id' => $skillHtml->id]);
    CandidateSkills::create(['candidate_id' => $candidate->id, 'skill_id' => $skillJs->id]);

    $application = Applications::factory()->create([
        'candidate_id' => $candidate->id,
        'job_vacant_id' => $vacancy->id,
    ]);

    $scoringService = new ScoringEngineService;
    $score = $scoringService->evaluateAndScore($application);

    // Kandidat menguasai 2 dari 3 tools, skor harus proporsional (>= 20 dari 30)
    expect($score->total_scores)->toBeGreaterThanOrEqual(20);
});

test('unrelated major receives zero points even if candidate has required degree level', function () {
    $candidate = Candidates::factory()->create();
    $vacancy = JobVacancies::factory()->create();

    $criteria = JobCriterias::factory()->create([
        'job_vacancy_id' => $vacancy->id,
        'criteria' => 'Pendidikan minimal S1 Accounting atau jurusan terkait',
        'point' => 50,
        'required' => true,
    ]);

    // Kandidat memiliki gelar S1 tetapi jurusan Sastra Inggris (tidak berkaitan dengan Accounting)
    CandidateEducations::create([
        'candidate_id' => $candidate->id,
        'degree' => 'S1',
        'major' => 'Sastra Inggris',
        'institution' => 'Universitas Negeri Jakarta',
    ]);

    $application = Applications::factory()->create([
        'candidate_id' => $candidate->id,
        'job_vacant_id' => $vacancy->id,
    ]);

    $scoringService = new ScoringEngineService;
    $score = $scoringService->evaluateAndScore($application);

    // Harus 0 poin karena jurusannya tidak berkaitan dengan yang diminta
    expect($score->total_scores)->toBe(0);
    expect($score->percentage)->toBe(0.0);
});

test('related major with lower degree receives partial points as an exception', function () {
    $candidate = Candidates::factory()->create();
    $vacancy = JobVacancies::factory()->create();

    $criteria = JobCriterias::factory()->create([
        'job_vacancy_id' => $vacancy->id,
        'criteria' => 'Pendidikan minimal S1 Accounting atau jurusan terkait',
        'point' => 50,
        'required' => true,
    ]);

    // Kandidat memiliki gelar D3 (di bawah S1) tetapi jurusannya Akuntansi (berkaitan)
    CandidateEducations::create([
        'candidate_id' => $candidate->id,
        'degree' => 'D3',
        'major' => 'Akuntansi',
        'institution' => 'Politeknik Negeri Jakarta',
    ]);

    $application = Applications::factory()->create([
        'candidate_id' => $candidate->id,
        'job_vacant_id' => $vacancy->id,
    ]);

    $scoringService = new ScoringEngineService;
    $score = $scoringService->evaluateAndScore($application);

    // Harus mendapatkan 50% poin (25 dari 50) karena bidang studinya berkaitan
    expect($score->total_scores)->toBe(25);
    expect($score->percentage)->toBe(50.0);
});

test('unrelated major with lower degree receives zero points', function () {
    $candidate = Candidates::factory()->create();
    $vacancy = JobVacancies::factory()->create();

    $criteria = JobCriterias::factory()->create([
        'job_vacancy_id' => $vacancy->id,
        'criteria' => 'Pendidikan minimal S1 Accounting atau jurusan terkait',
        'point' => 50,
        'required' => true,
    ]);

    // Kandidat memiliki gelar D3 dan jurusan Kebidanan (tidak berkaitan)
    CandidateEducations::create([
        'candidate_id' => $candidate->id,
        'degree' => 'D3',
        'major' => 'Kebidanan',
        'institution' => 'Akademi Kebidanan',
    ]);

    $application = Applications::factory()->create([
        'candidate_id' => $candidate->id,
        'job_vacant_id' => $vacancy->id,
    ]);

    $scoringService = new ScoringEngineService;
    $score = $scoringService->evaluateAndScore($application);

    expect($score->total_scores)->toBe(0);
    expect($score->percentage)->toBe(0.0);
});
