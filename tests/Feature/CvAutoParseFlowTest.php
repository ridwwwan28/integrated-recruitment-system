<?php

use App\Models\CandidateDocuments;
use App\Models\CandidateEducations;
use App\Models\CandidateExperiences;
use App\Models\Candidates;
use App\Models\CandidateSkills;
use App\Models\Skills;
use App\Services\CvParserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

test('auto-parse after create: CV document is stored and data is parsed into related tables', function () {
    Storage::fake('local');

    Skills::factory()->create(['name' => 'PHP']);
    Skills::factory()->create(['name' => 'Laravel']);

    $candidate = Candidates::factory()->create([
        'name' => 'Andi Wijaya',
        'email' => 'andi@example.com',
    ]);

    $cvContent = <<<'TEXT'
Andi Wijaya
Email: andi.wijaya@example.com
Telepon: 081234567890
Usia: 30 tahun
Domisili: Jakarta Selatan

PENDIDIKAN
S1 Teknik Informatika - Universitas Indonesia (2014 - 2018)

PENGALAMAN KERJA
Backend Developer pada PT Digital Nusantara (2018 - 2022)

KEAHLIAN
PHP (4 tahun)
Laravel (3 tahun)
TEXT;

    $filePath = 'cvs/andi_cv.txt';
    Storage::disk('local')->put($filePath, $cvContent);

    $cvDoc = CandidateDocuments::create([
        'candidate_id' => $candidate->id,
        'type' => 'cv',
        'filename' => 'andi_cv.txt',
        'file_path' => $filePath,
    ]);

    $parser = app(CvParserService::class);
    $parsedData = $parser->parseAllCandidateData($candidate);
    $parser->saveParsedDataToCandidate($candidate, $parsedData);

    $candidate->refresh();

    // Document was stored
    expect(CandidateDocuments::where('candidate_id', $candidate->id)->where('type', 'cv')->exists())->toBeTrue();

    // Personal info updated from CV
    expect($candidate->email)->toBe('andi.wijaya@example.com');
    expect($candidate->phone)->toBe('081234567890');
    expect($candidate->location)->toBe('Jakarta Selatan');

    // Education was parsed
    expect(CandidateEducations::where('candidate_id', $candidate->id)->count())->toBeGreaterThan(0);

    // Skills were parsed
    expect(CandidateSkills::where('candidate_id', $candidate->id)->count())->toBeGreaterThan(0);
    $skillNames = CandidateSkills::where('candidate_id', $candidate->id)
        ->with('skill')
        ->get()
        ->pluck('skill.name')
        ->toArray();
    expect($skillNames)->toContain('PHP');
});

test('standalone upload parse: uploading CV on existing candidate parses and updates all related tables', function () {
    Storage::fake('local');

    Skills::factory()->create(['name' => 'Python']);

    $candidate = Candidates::factory()->create([
        'name' => 'Sari Dewi',
        'email' => 'sari@example.com',
    ]);

    // Candidate has no CV initially
    expect(CandidateDocuments::where('candidate_id', $candidate->id)->count())->toBe(0);
    expect(CandidateEducations::where('candidate_id', $candidate->id)->count())->toBe(0);

    $cvContent = <<<'TEXT'
Sari Dewi
Email: sari.dewi@example.com
Telepon: 082198765432
Usia: 26 tahun
Domisili: Bandung

PENDIDIKAN
S1 Sistem Informasi - Universitas Padjajaran (2017 - 2021)

PENGALAMAN KERJA
Data Analyst pada PT Analitika Data (2021 - 2024)

KEAHLIAN
Python (3 tahun)
TEXT;

    $filePath = 'cvs/sari_cv.txt';
    Storage::disk('local')->put($filePath, $cvContent);

    // Simulate standalone upload action: upsert document then parse
    $candidate->documents()->updateOrCreate(
        ['candidate_id' => $candidate->id, 'type' => 'cv'],
        ['filename' => 'sari_cv.txt', 'file_path' => $filePath]
    );

    $parser = app(CvParserService::class);
    $parsedData = $parser->parseAllCandidateData($candidate);
    $parser->saveParsedDataToCandidate($candidate, $parsedData);

    $candidate->refresh();

    expect($candidate->email)->toBe('sari.dewi@example.com');
    expect($candidate->location)->toBe('Bandung');
    expect(CandidateEducations::where('candidate_id', $candidate->id)->count())->toBe(1);
    $edu = CandidateEducations::where('candidate_id', $candidate->id)->first();
    expect($edu->degree)->toBe('S1');
    expect($edu->institution)->toContain('Padjajaran');

    $skillNames = CandidateSkills::where('candidate_id', $candidate->id)
        ->with('skill')
        ->get()
        ->pluck('skill.name')
        ->toArray();
    expect($skillNames)->toContain('Python');
});

test('parse status: candidate without CV returns no parsed data', function () {
    $candidate = Candidates::factory()->create();

    expect(CandidateDocuments::where('candidate_id', $candidate->id)->count())->toBe(0);
    expect(CandidateEducations::where('candidate_id', $candidate->id)->count())->toBe(0);
    expect(CandidateExperiences::where('candidate_id', $candidate->id)->count())->toBe(0);
    expect(CandidateSkills::where('candidate_id', $candidate->id)->count())->toBe(0);
});

test('parse status: candidate with CV and parsed data reflects correct counts', function () {
    Storage::fake('local');

    Skills::factory()->create(['name' => 'Vue.js']);

    $candidate = Candidates::factory()->create(['name' => 'Rudi Hartono']);

    $cvContent = <<<'TEXT'
Rudi Hartono
Email: rudi.hartono@example.com
Domisili: Surabaya

PENDIDIKAN
S1 Ilmu Komputer - Universitas Airlangga (2015 - 2019)
S2 Magister Teknik Informatika - Universitas Airlangga (2019 - 2021)

PENGALAMAN KERJA
Frontend Developer pada PT Kreasi Digital (2021 - 2024)

KEAHLIAN
Vue.js (3 tahun)
TEXT;

    Storage::disk('local')->put('cvs/rudi_cv.txt', $cvContent);

    CandidateDocuments::create([
        'candidate_id' => $candidate->id,
        'type' => 'cv',
        'filename' => 'rudi_cv.txt',
        'file_path' => 'cvs/rudi_cv.txt',
    ]);

    $parser = app(CvParserService::class);
    $parsedData = $parser->parseAllCandidateData($candidate);
    $parser->saveParsedDataToCandidate($candidate, $parsedData);

    $candidate->refresh();

    expect(CandidateEducations::where('candidate_id', $candidate->id)->count())->toBeGreaterThanOrEqual(1);
    expect(CandidateExperiences::where('candidate_id', $candidate->id)->count())->toBeGreaterThanOrEqual(1);
    expect(CandidateSkills::where('candidate_id', $candidate->id)->count())->toBeGreaterThanOrEqual(1);

    $skillNames = CandidateSkills::where('candidate_id', $candidate->id)
        ->with('skill')
        ->get()
        ->pluck('skill.name')
        ->toArray();
    expect($skillNames)->toContain('Vue.js');
});
