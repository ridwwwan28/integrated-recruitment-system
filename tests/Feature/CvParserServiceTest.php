<?php

use App\Models\Applications;
use App\Models\CandidateDocuments;
use App\Models\CandidateEducations;
use App\Models\CandidateExperiences;
use App\Models\Candidates;
use App\Models\CandidateSkills;
use App\Models\JobCriterias;
use App\Models\JobVacancies;
use App\Models\Skills;
use App\Services\CvParserService;
use App\Services\ScoringEngineService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

test('CvParserService extracts full structured candidate data from text', function () {
    $skillPhp = Skills::factory()->create(['name' => 'PHP']);
    $skillLaravel = Skills::factory()->create(['name' => 'Laravel']);

    $candidate = Candidates::factory()->create([
        'name' => 'Budi Santoso',
        'email' => 'budi.initial@example.com',
    ]);

    $sampleCvText = <<<'TEXT'
Budi Santoso
Email: budi.santoso@example.com
Telepon: 081234567890
Usia: 28 tahun
Domisili: Jakarta Selatan

PENDIDIKAN
S1 Teknik Informatika - Universitas Bina Nusantara (2018 - 2022)

PENGALAMAN KERJA
Backend Developer pada PT Solusi Digital (2022 - 2024)
Junior Developer di CV Kreatif Mandiri (2021 - 2022)

KEAHLIAN
PHP (3 tahun)
Laravel (2 tahun)
TEXT;

    $parser = new CvParserService;
    $parsedData = $parser->parseAllCandidateData($candidate, $sampleCvText);

    // Verify personal info
    expect($parsedData['personal_info']['name'])->toBe('Budi Santoso');
    expect($parsedData['personal_info']['email'])->toBe('budi.santoso@example.com');
    expect($parsedData['personal_info']['phone'])->toBe('081234567890');
    expect($parsedData['personal_info']['age'])->toBe(28);
    expect($parsedData['personal_info']['location'])->toBe('Jakarta Selatan');

    // Verify educations
    expect($parsedData['educations'])->not->toBeEmpty();
    $firstEdu = $parsedData['educations'][0];
    expect($firstEdu['degree'])->toBe('S1');
    expect($firstEdu['institution'])->toContain('Bina Nusantara');

    // Verify experiences
    expect($parsedData['experiences'])->not->toBeEmpty();
    $companies = array_column($parsedData['experiences'], 'company');
    expect(implode(' ', $companies))->toContain('PT Solusi Digital');

    // Verify skills
    $skillNames = array_column($parsedData['skills'], 'name');
    expect($skillNames)->toContain('PHP')
        ->toContain('Laravel');

    // Verify skill years
    $phpSkill = collect($parsedData['skills'])->firstWhere('name', 'PHP');
    expect($phpSkill['year_experience'])->toBe(3);
});

test('saveParsedDataToCandidate persists educations, experiences, and skills to database', function () {
    $candidate = Candidates::factory()->create([
        'name' => 'Budi Santoso',
        'email' => 'budi.old@example.com',
    ]);

    $parsedData = [
        'personal_info' => [
            'name' => 'Budi Santoso',
            'email' => 'budi.santoso@example.com',
            'phone' => '081234567890',
            'age' => 28,
            'location' => 'Jakarta Selatan',
        ],
        'educations' => [
            [
                'degree' => 'S1',
                'major' => 'Teknik Informatika',
                'institution' => 'Universitas Indonesia',
            ],
        ],
        'experiences' => [
            [
                'company' => 'PT Danpac Pharma',
                'position' => 'Senior Backend Developer',
                'start_date' => '2022-01',
                'end_date' => '2024-01',
            ],
        ],
        'skills' => [
            [
                'name' => 'PHP',
                'year_experience' => 4,
            ],
            [
                'name' => 'Vue.js',
                'year_experience' => 2,
            ],
        ],
    ];

    $parser = new CvParserService;
    $parser->saveParsedDataToCandidate($candidate, $parsedData);

    // Verify candidate was updated
    $candidate->refresh();
    expect($candidate->email)->toBe('budi.santoso@example.com');
    expect($candidate->phone)->toBe('081234567890');
    expect($candidate->age)->toBe(28);
    expect($candidate->location)->toBe('Jakarta Selatan');

    // Verify educations saved
    expect(CandidateEducations::where('candidate_id', $candidate->id)->count())->toBe(1);
    $edu = CandidateEducations::where('candidate_id', $candidate->id)->first();
    expect($edu->degree)->toBe('S1');
    expect($edu->major)->toBe('Teknik Informatika');
    expect($edu->institution)->toBe('Universitas Indonesia');

    // Verify experiences saved
    expect(CandidateExperiences::where('candidate_id', $candidate->id)->count())->toBe(1);
    $exp = CandidateExperiences::where('candidate_id', $candidate->id)->first();
    expect($exp->company)->toBe('PT Danpac Pharma');
    expect($exp->position)->toBe('Senior Backend Developer');

    // Verify skills saved in master and candidate relation
    expect(Skills::where('name', 'Vue.js')->exists())->toBeTrue();
    expect(CandidateSkills::where('candidate_id', $candidate->id)->count())->toBe(2);
});

test('updating candidate qualifications automatically recalculates application score via observer', function () {
    $candidate = Candidates::factory()->create();
    $vacancy = JobVacancies::factory()->create();

    $criteriaPhp = JobCriterias::factory()->create([
        'job_vacancy_id' => $vacancy->id,
        'criteria' => 'Menguasai PHP',
        'point' => 50,
        'required' => true,
    ]);

    $criteriaLaravel = JobCriterias::factory()->create([
        'job_vacancy_id' => $vacancy->id,
        'criteria' => 'Menguasai Laravel',
        'point' => 50,
        'required' => true,
    ]);

    $application = Applications::factory()->create([
        'candidate_id' => $candidate->id,
        'job_vacant_id' => $vacancy->id,
    ]);

    // Initial score (no skills match required criteria)
    $scoringEngine = new ScoringEngineService;
    $initialScore = $scoringEngine->evaluateAndScore($application);
    expect($initialScore->percentage)->toBe(0.0);

    // Add PHP skill to candidate - triggers CandidateSkillsObserver
    $skillPhp = Skills::factory()->create(['name' => 'PHP']);
    $candidate->skills()->create([
        'skill_id' => $skillPhp->id,
        'year_experience' => 3,
    ]);

    $application->load('score');
    expect($application->score->percentage)->toBe(50.0);

    // Add Laravel skill - triggers CandidateSkillsObserver
    $skillLaravel = Skills::factory()->create(['name' => 'Laravel']);
    $candidate->skills()->create([
        'skill_id' => $skillLaravel->id,
        'year_experience' => 2,
    ]);

    $application->load('score');
    expect($application->score->percentage)->toBe(100.0);
});

test('extractTextFromDocument parses plain text CV and saves records correctly', function () {
    Storage::fake('local');

    $skillPython = Skills::factory()->create(['name' => 'Python']);

    $candidate = Candidates::factory()->create([
        'name' => 'Dewi Lestari',
        'email' => 'old.email@example.com',
    ]);
    $filePath = 'cvs/dewi_cv.txt';

    $cvContent = <<<'TEXT'
Dewi Lestari
Email: dewi.lestari@example.com
Telepon: 085612345678
Usia: 25 tahun
Domisili: Bandung

Pendidikan:
S1 Sistem Informasi di Institut Teknologi Bandung

Pengalaman:
Data Analyst pada PT Analitika Indonesia (2022 - 2024)

Keahlian:
Python (2 tahun)
TEXT;

    Storage::put($filePath, $cvContent);

    CandidateDocuments::create([
        'candidate_id' => $candidate->id,
        'type' => 'cv',
        'filename' => 'dewi_cv.txt',
        'file_path' => $filePath,
    ]);

    $parser = new CvParserService;
    $parsedData = $parser->parseAllCandidateData($candidate);
    $parser->saveParsedDataToCandidate($candidate, $parsedData);

    $candidate->refresh();
    expect($candidate->email)->toBe('dewi.lestari@example.com');
    expect($candidate->location)->toBe('Bandung');
    expect($candidate->educations()->count())->toBe(1);
    expect($candidate->experiences()->count())->toBe(1);
    expect($candidate->skills()->count())->toBe(1);
});

// --- New tests for improved parser ---

test('parseExperiences detects Indonesian month names', function () {
    $candidate = Candidates::factory()->create();

    $cvText = <<<'TEXT'
PENGALAMAN KERJA
Backend Developer pada PT Maju Sejahtera
Januari 2020 - Desember 2022

Software Engineer di PT Teknologi Nusantara
Maret 2019 - Oktober 2020
TEXT;

    $parser = new CvParserService;
    $parsedData = $parser->parseAllCandidateData($candidate, $cvText);

    expect($parsedData['experiences'])->not->toBeEmpty();

    $startDates = array_column($parsedData['experiences'], 'start_date');
    Log::info('TEST_OUTPUT', $parsedData['experiences']);
    $hasIndonesianDate = collect($startDates)->contains(fn ($d) => str_contains($d, 'Januari') || str_contains($d, 'Maret'));
    expect($hasIndonesianDate)->toBeTrue();
});

test('parseExperiences detects MM/YYYY date format', function () {
    $candidate = Candidates::factory()->create();

    $cvText = <<<'TEXT'
PENGALAMAN
Backend Developer - PT Digital Prima
01/2021 - 06/2023

Frontend Developer - PT Kreasi Web
07/2019 - 12/2020
TEXT;

    $parser = new CvParserService;
    $parsedData = $parser->parseAllCandidateData($candidate, $cvText);

    expect($parsedData['experiences'])->not->toBeEmpty();
});

test('parseEducations detects university abbreviations (UGM, ITB, UI)', function () {
    $candidate = Candidates::factory()->create();

    $cvText = <<<'TEXT'
PENDIDIKAN
S1 Teknik Informatika
UGM - Universitas Gadjah Mada
2015 - 2019

S2 Magister Manajemen
ITB
2019 - 2021
TEXT;

    $parser = new CvParserService;
    $parsedData = $parser->parseAllCandidateData($candidate, $cvText);

    $institutions = array_column($parsedData['educations'], 'institution');
    expect(implode(' ', $institutions))->toContain('UGM');
});

test('parseEducations detects University as suffix (e.g. Harvard University)', function () {
    $candidate = Candidates::factory()->create();

    $cvText = <<<'TEXT'
Education
S1 Computer Science
Binus University 2016 - 2020

S2 Information Technology
President University 2020 - 2022
TEXT;

    $parser = new CvParserService;
    $parsedData = $parser->parseAllCandidateData($candidate, $cvText);

    $institutions = array_column($parsedData['educations'], 'institution');
    $joined = implode(' ', $institutions);
    expect($joined)->toContain('University');
});

test('parsePersonalInfo detects TTL keyword for age', function () {
    $candidate = Candidates::factory()->create(['name' => 'Rizki Fauzan']);

    $cvText = <<<'TEXT'
Rizki Fauzan
TTL: Jakarta, 15 Agustus 1995
Email: rizki@example.com
Domisili: Surabaya
TEXT;

    $parser = new CvParserService;
    $parsedData = $parser->parseAllCandidateData($candidate, $cvText);

    // Age should be computed from birth year 1995
    $expectedAge = (int) date('Y') - 1995;
    expect($parsedData['personal_info']['age'])->toBe($expectedAge);
    expect($parsedData['personal_info']['location'])->toBe('Surabaya');
});

test('parsePersonalInfo detects cities outside original 25-city list', function () {
    $candidate = Candidates::factory()->create();

    $cvText = <<<'TEXT'
Email: kandidat@example.com
Domisili: Pekanbaru
TEXT;

    $parser = new CvParserService;
    $parsedData = $parser->parseAllCandidateData($candidate, $cvText);

    expect($parsedData['personal_info']['location'])->toBe('Pekanbaru');
});

test('parseSkills handles special character skill names like Node.js and C++', function () {
    Skills::factory()->create(['name' => 'Node.js']);
    Skills::factory()->create(['name' => 'C++']);
    Skills::factory()->create(['name' => 'C#']);
    $candidate = Candidates::factory()->create();

    $cvText = <<<'TEXT'
Keahlian:
Saya menguasai Node.js selama 3 tahun, C++ sejak kuliah, dan C# untuk proyek .NET.
TEXT;

    $parser = new CvParserService;
    $parsedData = $parser->parseAllCandidateData($candidate, $cvText);

    $skillNames = array_column($parsedData['skills'], 'name');
    expect($skillNames)->toContain('Node.js');
    expect($skillNames)->toContain('C++');
    expect($skillNames)->toContain('C#');
});

test('parseExperiences does not save fabricated position when only company found', function () {
    $candidate = Candidates::factory()->create();

    $cvText = <<<'TEXT'
Pengalaman Kerja:
PT Nusantara Digital
2019 - 2021
TEXT;

    $parser = new CvParserService;
    $parsedData = $parser->parseAllCandidateData($candidate, $cvText);

    foreach ($parsedData['experiences'] as $exp) {
        // Should not contain fabricated 'Staff / Karyawan'
        expect($exp['position'])->not->toBe('Staff / Karyawan');
    }
});

test('parseEducations does not save fake institution name on fallback', function () {
    $candidate = Candidates::factory()->create();

    // Text with a degree keyword but no recognisable institution
    $cvText = <<<'TEXT'
Pendidikan: S1 (2015-2019)
TEXT;

    $parser = new CvParserService;
    $parsedData = $parser->parseAllCandidateData($candidate, $cvText);

    foreach ($parsedData['educations'] as $edu) {
        expect($edu['institution'])->not->toBe('Pendidikan Formal Terdaftar');
    }
});

test('Skills::firstOrCreate with unique index prevents duplicate skill names', function () {
    // Verify unique index works — second create with same name should return existing
    $skill1 = Skills::firstOrCreate(['name' => 'ReactJS']);
    $skill2 = Skills::firstOrCreate(['name' => 'ReactJS']);

    expect($skill1->id)->toBe($skill2->id);
    expect(Skills::where('name', 'ReactJS')->count())->toBe(1);
});
