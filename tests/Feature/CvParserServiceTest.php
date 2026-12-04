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
use Illuminate\Support\Facades\Http;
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
    $parsedData = $parser->parseAllCandidateData($candidate, $sampleCvText, true);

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

test('CvParserService correctly parses candidate with unicode en-dash, international degrees, and non-PT companies', function () {
    $candidate = Candidates::factory()->create([
        'name' => 'Tsabitah Alifa Hamdani',
        'email' => 'tsabitah.test@example.com',
    ]);

    $sampleCvText = <<<'TEXT'
Tsabitah Alifa Hamdani
Depok, West Java | 082161043237 | tsabitah.test@example.com
SUMMARY
Bachelor’s degree in English Literature from Universitas Islam Negeri Sunan Gunung Djati Bandung.
Experienced in administrative and customer service roles, to address customer needs and enhance overall satisfaction.

EXPERIENCE
Global Excel Management
Claim Analyst (July 2024 – October 2026)
Contract
 Processed and analyse international medical and travel insurance claims.

Checkout and Proxy Warehouse Services (@ljhproxy on X/Twitter, @shirowuji on
Shopee)
E-commerce Business Owner (December 2020 – December 2025)
Fulltime
 Identified and promoted relevant products to prospective and existing customers.

HelloCation Korea
Customer Service Staff (Feb 2024 – May 2024)
Internship
 Responded promptly and professionally to customer inquiries via WhatsApp.

EDUCATION
Universitas Islam Negeri Sunan Gunung Djati Bandung (2018 - 2023)
Bachelor of Humanities / English Literature – GPA 3.4
TEXT;

    $parser = new CvParserService;
    $parsedData = $parser->parseAllCandidateData($candidate, $sampleCvText, true);

    // 1. Personal Info
    expect($parsedData['personal_info']['location'])->toBe('Depok, West Java');
    expect($parsedData['personal_info']['phone'])->toBe('082161043237');

    // 2. Educations
    expect($parsedData['educations'])->not->toBeEmpty();
    $edu = $parsedData['educations'][0];
    expect($edu['degree'])->toBe('S1');
    expect($edu['major'])->toBe('English Literature');
    expect($edu['institution'])->toContain('Universitas Islam Negeri Sunan Gunung Djati');

    // 3. Experiences
    expect($parsedData['experiences'])->toHaveCount(3);
    $companies = array_column($parsedData['experiences'], 'company');
    expect($companies)->toContain('Global Excel Management')
        ->toContain('Checkout And Proxy Warehouse Services')
        ->toContain('Hellocation Korea');

    $positions = array_column($parsedData['experiences'], 'position');
    expect($positions)->toContain('Claim Analyst')
        ->toContain('E-commerce Business Owner')
        ->toContain('Customer Service Staff');
});

test('ReparseCvCommand correctly re-parses candidate and calculates score', function () {
    $candidate = Candidates::factory()->create([
        'name' => 'Kandidat Uji',
        'email' => 'kandidat.uji@example.com',
    ]);

    $vacancy = JobVacancies::factory()->create(['title' => 'E-Commerce Specialist']);

    JobCriterias::create([
        'job_vacancy_id' => $vacancy->id,
        'criteria' => 'Pendidikan minimal S1',
        'point' => 50,
        'required' => true,
    ]);

    $application = Applications::create([
        'candidate_id' => $candidate->id,
        'job_vacant_id' => $vacancy->id,
        'status' => 'applied',
        'source' => 'Website',
    ]);

    $cvText = <<<'TEXT'
Kandidat Uji
Bandung, Jawa Barat | 08123456789 | kandidat.uji@example.com
PENDIDIKAN
Universitas Padjadjaran (2018 - 2022)
S1 Manajemen Bisnis
PENGALAMAN
PT Maju Bersama
Operations Staff (Januari 2022 - Desember 2024)
TEXT;

    $filePath = 'cv_tests/kandidat_uji.txt';
    Storage::put($filePath, $cvText);

    CandidateDocuments::create([
        'candidate_id' => $candidate->id,
        'type' => 'cv',
        'filename' => 'kandidat_uji.txt',
        'file_path' => $filePath,
    ]);

    $this->artisan('cv:reparse', ['candidate_id' => $candidate->id, '--force-heuristic' => true])
        ->assertSuccessful();

    $candidate->refresh();
    expect($candidate->educations()->count())->toBe(1);
    expect($candidate->experiences()->count())->toBe(1);
    expect($candidate->location)->toBe('Bandung, Jawa Barat');

    $appScore = $application->score()->first();
    expect($appScore)->not->toBeNull();
    expect($appScore->total_scores)->toBeGreaterThan(0);
});

test('CvParserService handles 2-column Non-ATS CV layout with parallel company and date', function () {
    $candidate = Candidates::factory()->create([
        'name' => 'Ameri Yulina',
        'email' => 'ameryyulina@gmail.com',
    ]);

    $nonAtsCvText = <<<'TEXT'
Ameri Yulina
ameryyulina@gmail.com | +62 895386957197 | Cipayung, Kota Depok

PENGALAMAN KERJA
PREVIEW MUSLIMWEAR                                             Januari 2026 - Sekarang
E-commerce & Ads Operations
• Mengelola operasional e-commerce marketplace

CV Bunga Lestari                                               Juni 2025 - Desember 2025
Admin E-commerce & Ads Support
• Mengatur harga promo dan voucher

PENDIDIKAN                                                     2020 - 2023
STT Terpadu Nurul Fikri
Teknik Informatika

PENGALAMAN ORGANISASI
Himpunan Mahasiswa Teknik Informatika                          2021 - 2022
Staff Divisi Humas
TEXT;

    $parser = new CvParserService;
    $parsedData = $parser->parseAllCandidateData($candidate, $nonAtsCvText, true);

    // Personal info
    expect($parsedData['personal_info']['phone'])->toBe('+62895386957197');
    expect($parsedData['personal_info']['location'])->toBe('Cipayung, Kota Depok');

    // Experiences: should strictly contain the 2 work experiences and NOT the organization
    expect($parsedData['experiences'])->toHaveCount(2);
    expect($parsedData['experiences'][0]['company'])->toBe('Preview Muslimwear');
    expect($parsedData['experiences'][0]['position'])->toBe('E-commerce & Ads Operations');
    expect($parsedData['experiences'][1]['company'])->toBe('CV Bunga Lestari');
    expect($parsedData['experiences'][1]['position'])->toBe('Admin E-commerce & Ads Support');

    // Educations: section isolated despite trailing dates in header
    expect($parsedData['educations'])->not->toBeEmpty();
    expect($parsedData['educations'][0]['institution'])->toContain('Nurul Fikri');
});

test('CvParserService filters educational institutions and student organizations from experiences', function () {
    $candidate = Candidates::factory()->create();

    $cvText = <<<'TEXT'
Budi Santoso
081234567890 | budi@example.com | Jakarta

PENGALAMAN
Universitas Indonesia                                          2021 - 2022
Asisten Laboratorium Komputer

PT Danpac Pharma                                               2022 - 2024
Backend Developer

Ikatan Mahasiswa Sawahlunto                                    2019 - 2020
Sekretaris
TEXT;

    $parser = new CvParserService;
    $parsedData = $parser->parseAllCandidateData($candidate, $cvText, true);

    $companies = array_column($parsedData['experiences'], 'company');
    expect($companies)->toContain('PT Danpac Pharma');
    expect(implode(' ', $companies))->not->toContain('Universitas Indonesia');
    expect(implode(' ', $companies))->not->toContain('Ikatan Mahasiswa');
});

test('CvParserService falls back to multimodal when document text layer is empty', function () {
    $candidate = Candidates::factory()->create([
        'name' => 'Elsa Asridani',
        'email' => 'elsa@example.com',
    ]);

    $filePath = 'cv_tests/empty_canvas.pdf';
    Storage::disk('local')->put($filePath, 'fake-binary-pdf-content');

    $cvDoc = CandidateDocuments::create([
        'candidate_id' => $candidate->id,
        'type' => 'cv',
        'filename' => 'elsa_canva.pdf',
        'file_path' => $filePath,
    ]);

    Http::fake([
        '*' => Http::response([
            'candidates' => [
                [
                    'content' => [
                        'parts' => [
                            [
                                'text' => json_encode([
                                    'personal_info' => [
                                        'name' => 'Elsa Asridani',
                                        'email' => 'elsa@example.com',
                                        'phone' => '087883545869',
                                        'age' => 26,
                                        'location' => 'Jakarta Timur',
                                    ],
                                    'educations' => [
                                        [
                                            'degree' => 'D3',
                                            'major' => 'Administrasi Bisnis',
                                            'institution' => 'Institut Stiami',
                                        ],
                                    ],
                                    'experiences' => [
                                        [
                                            'company' => 'PT Millenia Dharma Insani',
                                            'position' => 'Customer Service',
                                            'start_date' => '2024',
                                            'end_date' => 'Present',
                                        ],
                                    ],
                                    'skills' => [
                                        ['name' => 'Customer Service', 'year_experience' => 2],
                                    ],
                                ]),
                            ],
                        ],
                    ],
                ],
            ],
        ], 200),
    ]);

    config(['services.gemini.api_key' => 'fake-test-key']);

    $parser = new CvParserService;
    $parsedData = $parser->parseAllCandidateData($candidate, '');

    expect($parsedData['personal_info']['name'])->toBe('Elsa Asridani');
    expect($parsedData['personal_info']['location'])->toBe('Jakarta Timur');
    expect($parsedData['educations'])->toHaveCount(1);
    expect($parsedData['educations'][0]['institution'])->toBe('Institut Stiami');
    expect($parsedData['experiences'])->toHaveCount(1);
    expect($parsedData['experiences'][0]['company'])->toBe('PT Millenia Dharma Insani');
    expect($parsedData['skills'])->toHaveCount(1);
});

test('normalizeDegree correctly maps various degree formats to standard Filament options', function () {
    // S1 variations
    expect(CvParserService::normalizeDegree('Bachelor'))->toBe('S1');
    expect(CvParserService::normalizeDegree('Bachelor of Arts'))->toBe('S1');
    expect(CvParserService::normalizeDegree("Bachelor's Degree"))->toBe('S1');
    expect(CvParserService::normalizeDegree('Sarjana'))->toBe('S1');
    expect(CvParserService::normalizeDegree('S.Kom'))->toBe('S1');
    expect(CvParserService::normalizeDegree('B.Sc'))->toBe('S1');
    expect(CvParserService::normalizeDegree('S1'))->toBe('S1');

    // SMA/SMK variations
    expect(CvParserService::normalizeDegree('SMA'))->toBe('SMA/SMK');
    expect(CvParserService::normalizeDegree('SMK'))->toBe('SMA/SMK');
    expect(CvParserService::normalizeDegree('High School'))->toBe('SMA/SMK');
    expect(CvParserService::normalizeDegree('SMU'))->toBe('SMA/SMK');
    expect(CvParserService::normalizeDegree('Sekolah Menengah Kejuruan'))->toBe('SMA/SMK');
    expect(CvParserService::normalizeDegree('SMA/SMK'))->toBe('SMA/SMK');

    // D3 variations
    expect(CvParserService::normalizeDegree('Associate'))->toBe('D3');
    expect(CvParserService::normalizeDegree('Associate Degree'))->toBe('D3');
    expect(CvParserService::normalizeDegree('Diploma 3'))->toBe('D3');
    expect(CvParserService::normalizeDegree('Ahli Madya'))->toBe('D3');
    expect(CvParserService::normalizeDegree('D3'))->toBe('D3');

    // D4 variations
    expect(CvParserService::normalizeDegree('D4'))->toBe('D4');
    expect(CvParserService::normalizeDegree('Diploma 4'))->toBe('D4');
    expect(CvParserService::normalizeDegree('Sarjana Terapan'))->toBe('D4');

    // S2 variations
    expect(CvParserService::normalizeDegree('Master'))->toBe('S2');
    expect(CvParserService::normalizeDegree('Magister'))->toBe('S2');
    expect(CvParserService::normalizeDegree('MBA'))->toBe('S2');
    expect(CvParserService::normalizeDegree('M.Sc'))->toBe('S2');
    expect(CvParserService::normalizeDegree('S2'))->toBe('S2');

    // S3 variations
    expect(CvParserService::normalizeDegree('Doctor'))->toBe('S3');
    expect(CvParserService::normalizeDegree('Doctorate'))->toBe('S3');
    expect(CvParserService::normalizeDegree('Ph.D'))->toBe('S3');
    expect(CvParserService::normalizeDegree('Doktoral'))->toBe('S3');
    expect(CvParserService::normalizeDegree('S3'))->toBe('S3');
});

test('CandidateEducations automatically normalizes degree on get and set', function () {
    $candidate = Candidates::factory()->create();

    $eduBachelor = $candidate->educations()->create([
        'degree' => 'Bachelor',
        'major' => 'Business Management',
        'institution' => 'Tarumanagara University',
    ]);
    expect($eduBachelor->degree)->toBe('S1');

    $eduSma = $candidate->educations()->create([
        'degree' => 'SMA',
        'major' => 'IPS',
        'institution' => 'SMA Katolik Sang Timur',
    ]);
    expect($eduSma->degree)->toBe('SMA/SMK');

    $eduAssociate = $candidate->educations()->create([
        'degree' => 'Associate',
        'major' => 'Finance',
        'institution' => 'Universitas Padjadjaran',
    ]);
    expect($eduAssociate->degree)->toBe('D3');
});

test('parseEducations detects high school institutions with SMA and SMK prefix', function () {
    $cvText = <<<'TEXT'
PENDIDIKAN
SMA Katolik Sang Timur
Jurusan IPS
2015 - 2018

Tarumanagara University
Bachelor of Business Management
2018 - 2022
TEXT;

    $parser = new CvParserService;
    $educations = $parser->parseEducations($cvText);

    expect($educations)->not->toBeEmpty();
    $degrees = array_column($educations, 'degree');
    expect($degrees)->toContain('SMA/SMK');
    expect($degrees)->toContain('S1');
});

test('saveParsedDataToCandidate updates candidate name and formats each word with capital letter', function () {
    $candidate = Candidates::factory()->create([
        'name' => 'rininta anggita',
        'email' => 'rininta@example.com',
    ]);

    $parsedData = [
        'personal_info' => [
            'name' => 'RININTA ANGGITA',
            'email' => 'rininta@example.com',
            'phone' => '081234567890',
            'location' => 'Jakarta Barat',
        ],
    ];

    $parser = new CvParserService;
    $parser->saveParsedDataToCandidate($candidate, $parsedData);

    $candidate->refresh();
    expect($candidate->name)->toBe('Rininta Anggita');
});

test('saveParsedDataToCandidate preserves candidate name when parsed name is a generic placeholder', function () {
    $candidate = Candidates::factory()->create([
        'name' => 'Siti Rahma',
        'email' => 'siti@example.com',
    ]);

    $parsedData = [
        'personal_info' => [
            'name' => 'Candidate Full Name',
            'email' => 'siti@example.com',
        ],
    ];

    $parser = new CvParserService;
    $parser->saveParsedDataToCandidate($candidate, $parsedData);

    $candidate->refresh();
    expect($candidate->name)->toBe('Siti Rahma');
});

test('extractPersonalInfo extracts candidate name in Title Case from CV text even if candidate already had a name', function () {
    $candidate = Candidates::factory()->create([
        'name' => 'old temporary name',
    ]);

    $cvText = <<<'TEXT'
dewi lestari
Email: dewi@example.com
Telepon: 081234567890
Domisili: Bandung

Pendidikan:
S1 Sistem Informasi
TEXT;

    $parser = new CvParserService;
    $personal = $parser->parsePersonalInfo($cvText, $candidate);

    expect($personal['name'])->toBe('Dewi Lestari');
});

test('sanitizeCandidateName trims and formats names to Title Case', function () {
    expect(CvParserService::sanitizeCandidateName('RININTA ANGGITA'))->toBe('Rininta Anggita');
    expect(CvParserService::sanitizeCandidateName('budi santoso'))->toBe('Budi Santoso');
    expect(CvParserService::sanitizeCandidateName(' "john doe" '))->toBe('John Doe');
    expect(CvParserService::sanitizeCandidateName(''))->toBe('');
});

test('parsePersonalInfo correctly splits CamelCase name and rejects job title under it', function () {
    $candidate = Candidates::factory()->create([
        'name' => 'Candidate',
        'email' => 'sanvinzah@gmail.com',
    ]);

    $cvText = <<<'TEXT'
SandhikaHamzah
Fullstack Web Developer
Kota Depok, Jawa Barat | 0812-2253-2975 | sanvinzah@gmail.com
linkedin.com/in/sandhika-hamzah | Portofolio Web
TEXT;

    $parser = new CvParserService;
    $personal = $parser->parsePersonalInfo($cvText, $candidate);

    expect($personal['name'])->toBe('Sandhika Hamzah');
});

test('parsePersonalInfo ignores job titles and professions at the top of CV and extracts real name', function () {
    $candidate = Candidates::factory()->create([
        'name' => 'Candidate',
    ]);

    $cvText = <<<'TEXT'
Frontend Software Engineer
Ahmad Fauzi
Email: ahmad@example.com
Telepon: 081234567890
TEXT;

    $parser = new CvParserService;
    $personal = $parser->parsePersonalInfo($cvText, $candidate);

    expect($personal['name'])->toBe('Ahmad Fauzi');
});

test('extractNameFromCvFilename extracts candidate name from document filename', function () {
    $candidate = Candidates::factory()->create();
    $candidate->documents()->create([
        'type' => 'cv',
        'filename' => '4ia18-sandhika-hamzah-1794824271.pdf',
        'file_path' => 'cv/4ia18-sandhika-hamzah-1794824271.pdf',
    ]);

    $parser = new CvParserService;
    $extracted = $parser->extractNameFromCvFilename($candidate);

    expect($extracted)->toBe('sandhika hamzah');
});

test('saveParsedDataToCandidate rejects job titles from overwriting candidate name', function () {
    $candidate = Candidates::factory()->create([
        'name' => 'Sandhika Hamzah',
        'email' => 'sanvinzah@gmail.com',
    ]);

    $parsedData = [
        'personal_info' => [
            'name' => 'Fullstack Web Developer',
            'email' => 'sanvinzah@gmail.com',
        ],
    ];

    $parser = new CvParserService;
    $parser->saveParsedDataToCandidate($candidate, $parsedData);

    $candidate->refresh();
    expect($candidate->name)->toBe('Sandhika Hamzah');
});

test('sanitizeCandidateEmail trims and converts email addresses to lowercase', function () {
    expect(CvParserService::sanitizeCandidateEmail('Budi.Santoso@Gmail.COM'))->toBe('budi.santoso@gmail.com');
    expect(CvParserService::sanitizeCandidateEmail('  RININTA@EXAMPLE.COM  '))->toBe('rininta@example.com');
    expect(CvParserService::sanitizeCandidateEmail(''))->toBe('');
    expect(CvParserService::sanitizeCandidateEmail(null))->toBe('');
});

test('saveParsedDataToCandidate converts candidate email to lowercase and skips generic placeholder', function () {
    $candidate = Candidates::factory()->create([
        'name' => 'Budi Santoso',
        'email' => 'initial@example.com',
    ]);

    $parser = new CvParserService;

    // Email huruf kapital/campuran harus disimpan sebagai huruf kecil semua
    $parser->saveParsedDataToCandidate($candidate, [
        'personal_info' => [
            'name' => 'Budi Santoso',
            'email' => '  Budi.Santoso@Gmail.COM ',
        ],
    ]);

    $candidate->refresh();
    expect($candidate->email)->toBe('budi.santoso@gmail.com');

    // Placeholder contoh dari prompt AI tidak boleh menimpa email asli kandidat
    $parser->saveParsedDataToCandidate($candidate, [
        'personal_info' => [
            'name' => 'Budi Santoso',
            'email' => 'Candidate@Email.com',
        ],
    ]);

    $candidate->refresh();
    expect($candidate->email)->toBe('budi.santoso@gmail.com');
});

test('parseWithAi normalizes uppercase email in AI response to lowercase', function () {
    Http::fake([
        '*' => Http::response([
            'candidates' => [
                [
                    'content' => [
                        'parts' => [
                            [
                                'text' => json_encode([
                                    'personal_info' => [
                                        'name' => 'Sandhika Hamzah',
                                        'email' => 'Sanvinzah.Dev@GMAIL.COM',
                                        'phone' => '081222532975',
                                        'age' => 24,
                                        'location' => 'Depok',
                                    ],
                                    'educations' => [],
                                    'experiences' => [],
                                    'skills' => [],
                                ]),
                            ],
                        ],
                    ],
                ],
            ],
        ], 200),
    ]);

    config(['services.gemini.api_key' => 'fake-test-key']);

    $parser = new CvParserService;
    $parsedData = $parser->parseWithAi('Sandhika Hamzah - Sanvinzah.Dev@GMAIL.COM');

    expect($parsedData)->not->toBeNull();
    expect($parsedData['personal_info']['email'])->toBe('sanvinzah.dev@gmail.com');
});

test('parsePersonalInfo extracts email in lowercase from CV text', function () {
    $candidate = Candidates::factory()->create([
        'email' => 'old@example.com',
    ]);

    $cvText = <<<'TEXT'
Siti Rahma
Email: Siti.Rahma99@YAHOO.CO.ID
Telepon: 081234567890
TEXT;

    $parser = new CvParserService;
    $personal = $parser->parsePersonalInfo($cvText, $candidate);

    expect($personal['email'])->toBe('siti.rahma99@yahoo.co.id');
});

test('parsePersonalInfo extracts single-word Indonesian name and ignores university name below it', function () {
    $candidate = Candidates::factory()->create([
        'name' => 'New Candidate',
        'email' => 'jjumiati078@gmail.com',
    ]);

    $cvText = <<<'TEXT'
JUMIATI
Human Resources
085888436850 | jjumiati078@gmail.com |
Cengkareng Jakarta Barat - DKI Jakarta, Indonesia.

Profil
Lulusan Diploma Tiga (D3) Komputerisasi Akuntansi dengan pengalaman lebih dari 5 tahun.

Pendidikan
Universitas Bina Sarana Informatika Jakarta
2008 - 2011
TEXT;

    $parser = new CvParserService;
    $personal = $parser->parsePersonalInfo($cvText, $candidate);

    expect($personal['name'])->toBe('Jumiati');
});

test('parsePersonalInfo rejects sentence fragments with periods and preserves valid existing candidate name', function () {
    $candidate = Candidates::factory()->create([
        'name' => 'Silviana Rizqi',
        'email' => 'silvianarizqi66@gmail.com',
    ]);

    $cvText = <<<'TEXT'
Marketing & Purchasing Staff dengan pengalaman 3+ tahun di industri retail kecantikan. Berpengalaman
dalam negosiasi supplier dan brand, pengelolaan inventory, serta perencanaan campaign marketplace.
Menganalisis kompetitor dan menyesuaikan strategi harga, menggunakan ERP untuk memantau stok dan
biaya pembelian.
organizational efficiency.
Tajur Halang Bogor. Jawa

Keahlian
Inventory & Stock Control | Microsoft Excel
TEXT;

    $parser = new CvParserService;
    $personal = $parser->parsePersonalInfo($cvText, $candidate);

    expect($personal['name'])->toBe('Silviana Rizqi');
});

test('extractNameFromCvFilename stops at Jobstreet job title suffix and deduplicates consecutive identical words', function () {
    $parser = new CvParserService;

    $irfan = Candidates::factory()->create();
    $irfan->documents()->create([
        'type' => 'cv',
        'filename' => 'Muhamad Irfan Abdillah Compensation & Benefit Resume.pdf',
        'file_path' => 'cv/irfan.pdf',
    ]);
    expect($parser->extractNameFromCvFilename($irfan))->toBe('Muhamad Irfan Abdillah');

    $jumiati = Candidates::factory()->create();
    $jumiati->documents()->create([
        'type' => 'cv',
        'filename' => 'jumiati jumiati Compensation & Benefit Resume.pdf',
        'file_path' => 'cv/jumiati.pdf',
    ]);
    expect($parser->extractNameFromCvFilename($jumiati))->toBe('jumiati');
});

test('saveParsedDataToCandidate rejects institutions, sentence fragments, job titles, and low-confidence filename overwrites', function () {
    $parser = new CvParserService;

    $candidate = Candidates::factory()->create([
        'name' => 'Muhamad Irfan Abdillah',
        'email' => 'irfanabdillah22@gmail.com',
    ]);

    foreach ([
        'Biaya Pembelian.',
        'Organizational Efficiency.',
        'Tajur Halang Bogor. Jawa',
        'Universitas Bina Sarana Informatika Jakarta',
        'Muhamad Irfan Abdillah Compensation Benefit',
    ] as $invalidName) {
        $parser->saveParsedDataToCandidate($candidate, [
            'personal_info' => [
                'name' => $invalidName,
                'email' => 'irfanabdillah22@gmail.com',
            ],
        ]);
        $candidate->refresh();
        expect($candidate->name)->toBe('Muhamad Irfan Abdillah');
    }

    // Jika nama email sudah valid dan sumber heuristik berasal dari filename, jangan timpa nama email
    $parser->saveParsedDataToCandidate($candidate, [
        'personal_info' => [
            'name' => 'Irfan Resume',
            '_name_source' => 'filename',
        ],
    ]);
    $candidate->refresh();
    expect($candidate->name)->toBe('Muhamad Irfan Abdillah');
});

test('parseAllCandidateData keeps metadata clean when document text is empty and AI is disabled', function () {
    config([
        'services.gemini.api_key' => null,
        'services.openai.api_key' => null,
    ]);

    $candidate = Candidates::factory()->create([
        'name' => 'Muhamad Irfan Abdillah',
        'email' => 'irfanabdillah22@gmail.com',
        'location' => 'Jakarta',
    ]);

    $parser = new CvParserService;
    $parsedData = $parser->parseAllCandidateData($candidate, '');

    expect($parsedData['personal_info']['name'])->toBe('Muhamad Irfan Abdillah')
        ->and($parsedData['educations'])->toBe([])
        ->and($parsedData['experiences'])->toBe([])
        ->and($parsedData['skills'])->toBe([]);
});

test('parseExperiences does not mistake section headers or pure job titles as company names', function () {
    $cvText = <<<'TEXT'
Pengalaman Kerja
PT Maju Jaya Abadi
HR Generalist
Agustus 2025 - Sekarang

Keahlian
Februari 2022 - Februari 2023
Personal Assistant
TEXT;

    $parser = new CvParserService;
    $experiences = $parser->parseExperiences($cvText);

    $companies = array_filter(array_column($experiences, 'company'));
    expect($companies)->not->toContain('Keahlian')
        ->and($companies)->not->toContain('Hr Generalist')
        ->and($companies)->not->toContain('Personal Assistant');
});
