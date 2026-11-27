<?php

use App\Models\ApplicationHistories;
use App\Models\Applications;
use App\Models\Candidates;
use App\Models\JobCriterias;
use App\Models\JobVacancies;
use App\Models\Skills;
use App\Services\ScoringEngineService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('changing job vacancy on application clears old criteria details and recalculates score for new vacancy', function () {
    // 1. Siapkan data lowongan A dan lowongan B
    $vacancyA = JobVacancies::factory()->create(['title' => 'IT Developer']);
    $critA1 = JobCriterias::factory()->create([
        'job_vacancy_id' => $vacancyA->id,
        'criteria' => 'Menguasai PHP Laravel',
        'point' => 50,
        'required' => true,
    ]);
    $critA2 = JobCriterias::factory()->create([
        'job_vacancy_id' => $vacancyA->id,
        'criteria' => 'Menguasai Database MySQL',
        'point' => 50,
        'required' => false,
    ]);

    $vacancyB = JobVacancies::factory()->create(['title' => 'Ecommerce Specialist']);
    $critB1 = JobCriterias::factory()->create([
        'job_vacancy_id' => $vacancyB->id,
        'criteria' => 'Menguasai Marketplace Shopee Tokopedia',
        'point' => 60,
        'required' => true,
    ]);
    $critB2 = JobCriterias::factory()->create([
        'job_vacancy_id' => $vacancyB->id,
        'criteria' => 'Pengalaman Campaign Digital',
        'point' => 40,
        'required' => false,
    ]);

    // 2. Siapkan kandidat dengan keahlian PHP Laravel
    $candidate = Candidates::factory()->create(['name' => 'Budi Santoso']);
    $skillPhp = Skills::factory()->create(['name' => 'PHP Laravel']);
    $candidate->skills()->create([
        'skill_id' => $skillPhp->id,
        'year_experience' => 2,
    ]);

    // 3. Buat lamaran untuk Lowongan A dan hitung skor awal
    $application = Applications::create([
        'candidate_id' => $candidate->id,
        'job_vacant_id' => $vacancyA->id,
        'status' => 'applied',
        'source' => 'Direct',
    ]);

    $scoringEngine = app(ScoringEngineService::class);
    $initialScore = $scoringEngine->evaluateAndScore($application);

    expect($initialScore->details()->count())->toBe(2);
    expect($initialScore->details->pluck('criteria_id')->all())->toEqualCanonicalizing([$critA1->id, $critA2->id]);

    // 4. Ubah lowongan lamaran dari Lowongan A ke Lowongan B
    $application->update(['job_vacant_id' => $vacancyB->id]);

    // 5. Muat ulang relasi skor lamaran
    $application->load(['score.details', 'histories']);
    $updatedScore = $application->score;

    expect($updatedScore)->not->toBeNull();

    // Pastikan kriteria Lowongan A (critA1 & critA2) telah terhapus
    $currentCriteriaIds = $updatedScore->details()->pluck('criteria_id')->all();
    expect($currentCriteriaIds)->not->toContain($critA1->id);
    expect($currentCriteriaIds)->not->toContain($critA2->id);

    // Pastikan hanya kriteria Lowongan B yang tersimpan
    expect($currentCriteriaIds)->toEqualCanonicalizing([$critB1->id, $critB2->id]);
    expect($updatedScore->details()->count())->toBe(2);

    // Verifikasi riwayat perubahan lowongan tercatat di ApplicationHistories
    $history = ApplicationHistories::where('application_id', $application->id)
        ->where('notes', 'like', '%Lowongan pekerjaan diubah%')
        ->first();

    expect($history)->not->toBeNull();
    expect($history->notes)->toContain('IT Developer');
    expect($history->notes)->toContain('Ecommerce Specialist');
});

test('evaluating score when vacancy has no criteria cleans up all criteria details', function () {
    $vacancyEmpty = JobVacancies::factory()->create(['title' => 'General Staff']);
    $candidate = Candidates::factory()->create();

    $application = Applications::create([
        'candidate_id' => $candidate->id,
        'job_vacant_id' => $vacancyEmpty->id,
        'status' => 'applied',
    ]);

    $scoringEngine = app(ScoringEngineService::class);
    $score = $scoringEngine->evaluateAndScore($application);

    expect($score->details()->count())->toBe(0);
    expect($score->total_scores)->toBe(0);
    expect($score->max_scores)->toBe(0);
    expect((float) $score->percentage)->toBe(0.0);
});
