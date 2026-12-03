<?php

use App\Filament\Resources\Candidates\CandidatesResource;
use App\Filament\Resources\Candidates\Pages\EditCandidates;
use App\Jobs\ParseAndScoreCvJob;
use App\Models\Applications;
use App\Models\CandidateDocuments;
use App\Models\Candidates;
use App\Models\EmailIngestionLogs;
use App\Models\JobCriterias;
use App\Models\JobVacancies;
use App\Models\User;
use App\Services\CandidateResolutionService;
use App\Services\CvParserService;
use App\Services\ImapIngestionService;
use App\Services\ScoringEngineService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Webklex\PHPIMAP\Address;
use Webklex\PHPIMAP\Attachment;
use Webklex\PHPIMAP\Attribute;
use Webklex\PHPIMAP\Message;
use Webklex\PHPIMAP\Support\AttachmentCollection;

uses(RefreshDatabase::class);

test('same sender email applying twice for different vacancies resolves to single candidate even when CV overwrote email', function () {
    Storage::fake('local');
    Storage::fake('public');

    config(['services.gemini.api_key' => 'fake-test-key']);
    Http::fake([
        '*' => Http::response([
            'candidates' => [
                [
                    'content' => [
                        'parts' => [
                            [
                                'text' => json_encode([
                                    'personal_info' => [
                                        'name' => 'Iman Sujaya',
                                        'email' => 'sujayaimancrr7@gmail.com',
                                        'phone' => '081234567890',
                                        'age' => 27,
                                        'location' => 'Bandung, Jawa Barat',
                                    ],
                                    'educations' => [
                                        [
                                            'degree' => 'S1',
                                            'major' => 'Ilmu Komunikasi',
                                            'institution' => 'Universitas Padjadjaran',
                                        ],
                                    ],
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

    $vacancy1 = JobVacancies::factory()->create(['title' => 'Digital Marketing Lead']);
    $vacancy2 = JobVacancies::factory()->create(['title' => 'Social Media Specialist']);

    $service = new ImapIngestionService;

    // Email 1 masuk dari sujayaiman199@gmail.com dengan lampiran CV PDF (berisi sujayaimancrr7@gmail.com)
    $msg1 = Mockery::mock(Message::class);
    $msg1->shouldReceive('getMessageId')->andReturn(new Attribute('message_id', '<msg-iman-1@mail.gmail.com>'));
    $msg1->shouldReceive('getUid')->andReturn(2660);
    $msg1->shouldReceive('getSubject')->andReturn('Lamaran Digital Marketing Lead');
    $msg1->shouldReceive('getFrom')->andReturn([new Address((object) ['mail' => 'sujayaiman199@gmail.com', 'personal' => 'Iman Sujaya'])]);
    $msg1->shouldReceive('hasTextBody')->andReturn(true);
    $msg1->shouldReceive('getTextBody')->andReturn('Halo HRD, terlampir lamaran saya untuk Digital Marketing Lead.');

    $att1 = Mockery::mock(Attachment::class);
    $att1->shouldReceive('getName')->andReturn('CV_Iman_Sujaya_Bersih_2026.pdf');
    $att1->shouldReceive('getExtension')->andReturn('pdf');
    $att1->shouldReceive('getContent')->andReturn('fake-binary-pdf-content');
    $msg1->shouldReceive('getAttachments')->andReturn(new AttachmentCollection([$att1]));

    $stats = ['total_checked' => 2, 'created_count' => 0, 'skipped_count' => 0, 'failed_count' => 0];
    $service->processMessage($msg1, $stats, false);

    expect(Candidates::count())->toBe(1);
    $candidate = Candidates::first();
    expect($candidate->email)->toBe('sujayaimancrr7@gmail.com');

    // Email 2 masuk 13 detik kemudian dari sujayaiman199@gmail.com untuk lowongan berbeda
    $msg2 = Mockery::mock(Message::class);
    $msg2->shouldReceive('getMessageId')->andReturn(new Attribute('message_id', '<msg-iman-2@mail.gmail.com>'));
    $msg2->shouldReceive('getUid')->andReturn(2661);
    $msg2->shouldReceive('getSubject')->andReturn('Lamaran Social Media Specialist');
    $msg2->shouldReceive('getFrom')->andReturn([new Address((object) ['mail' => 'sujayaiman199@gmail.com', 'personal' => 'Iman Sujaya'])]);
    $msg2->shouldReceive('hasTextBody')->andReturn(true);
    $msg2->shouldReceive('getTextBody')->andReturn('Halo HRD, terlampir lamaran saya untuk Social Media Specialist.');

    $att2 = Mockery::mock(Attachment::class);
    $att2->shouldReceive('getName')->andReturn('CV_Iman_Sujaya_Bersih_2026.pdf');
    $att2->shouldReceive('getExtension')->andReturn('pdf');
    $att2->shouldReceive('getContent')->andReturn('fake-binary-pdf-content');
    $msg2->shouldReceive('getAttachments')->andReturn(new AttachmentCollection([$att2]));

    $service->processMessage($msg2, $stats, false);

    // Tetap 1 kandidat tunggal dengan 2 lamaran posisi berbeda dan 1 dokumen CV tanpa duplikasi
    expect(Candidates::count())->toBe(1);
    expect(Applications::count())->toBe(2);
    expect(CandidateDocuments::count())->toBe(1);

    $applications = Applications::orderBy('id')->get();
    expect($applications[0]->candidate_id)->toBe($candidate->id);
    expect($applications[0]->job_vacant_id)->toBe($vacancy1->id);
    expect($applications[1]->candidate_id)->toBe($candidate->id);
    expect($applications[1]->job_vacant_id)->toBe($vacancy2->id);
    expect(EmailIngestionLogs::where('status', 'success')->count())->toBe(2);
});

test('candidate applying from two different sender emails auto-merges when CV email matches existing candidate', function () {
    $vacancy1 = JobVacancies::factory()->create(['title' => 'Sales Promotion Officer']);
    $vacancy2 = JobVacancies::factory()->create(['title' => 'Product Executive']);

    // Kandidat #1 sudah ada dengan email utama adnandwisesa098@gmail.com
    $existingCandidate = Candidates::factory()->create([
        'name' => 'Adnan Dwisesa Putra',
        'email' => 'adnandwisesa098@gmail.com',
        'phone' => '-',
        'location' => '-',
    ]);
    $app1 = Applications::factory()->create([
        'candidate_id' => $existingCandidate->id,
        'job_vacant_id' => $vacancy1->id,
    ]);

    // Email kedua masuk dari email berbeda dwisesadnan@gmail.com (sempat membuat kandidat sementara)
    $tempCandidate = Candidates::factory()->create([
        'name' => 'Adnan Dwisesa',
        'email' => 'dwisesadnan@gmail.com',
        'phone' => '081234567890',
        'location' => 'Bogor',
    ]);
    $app2 = Applications::factory()->create([
        'candidate_id' => $tempCandidate->id,
        'job_vacant_id' => $vacancy2->id,
    ]);

    // Jalankan ParseAndScoreCvJob dengan teks CV yang mencantumkan email utama adnandwisesa098@gmail.com
    $cvText = <<<'TEXT'
Raden Adnan Dwisesa Putra
Email: adnandwisesa098@gmail.com
Telepon: 081234567890
Domisili: Bogor

Pendidikan:
S1 Manajemen
TEXT;

    (new ParseAndScoreCvJob($app2->id, $cvText))->handle(
        app(CvParserService::class),
        app(ScoringEngineService::class)
    );

    // Kandidat sementara harus tergabung otomatis ke existingCandidate dan dihapus
    expect(Candidates::count())->toBe(1);
    expect(Candidates::find($tempCandidate->id))->toBeNull();

    $existingCandidate->refresh();
    expect($existingCandidate->email)->toBe('adnandwisesa098@gmail.com');
    expect($existingCandidate->applications()->count())->toBe(2);
    expect($app2->fresh()->candidate_id)->toBe($existingCandidate->id);
});

test('api ingestion resolves existing candidate by normalized phone number when email differs', function () {
    $user = User::factory()->create();
    $vacancy1 = JobVacancies::factory()->create(['title' => 'Backend Developer']);
    $vacancy2 = JobVacancies::factory()->create(['title' => 'IT Development']);

    $existingCandidate = Candidates::factory()->create([
        'name' => 'Siti Rahma',
        'email' => 'siti.lama@gmail.com',
        'phone' => '+62 812-9988-7766',
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/applications/ingest', [
            'job_vacancy_id' => $vacancy2->id,
            'candidate_name' => 'Siti Rahma',
            'candidate_email' => 'siti.baru@yahoo.com',
            'candidate_phone' => '081299887766',
            'source' => 'LinkedIn',
        ]);

    $response->assertStatus(201);

    expect(Candidates::count())->toBe(1);
    $appId = $response->json('application_id');
    expect(Applications::find($appId)?->candidate_id)->toBe($existingCandidate->id);
});

test('CandidateResolutionService findOrCreateCandidate matches email case-insensitively', function () {
    $existing = Candidates::factory()->create([
        'name' => 'Budi Santoso',
        'email' => 'budi.santoso@gmail.com',
    ]);

    $resolver = app(CandidateResolutionService::class);
    $found = $resolver->findOrCreateCandidate([
        'name' => 'BUDI SANTOSO',
        'email' => '  Budi.Santoso@GMAIL.COM ',
    ]);

    expect($found->id)->toBe($existing->id);
    expect(Candidates::count())->toBe(1);
});

test('EditCandidates parseCv action auto-merges duplicate candidate and redirects to canonical profile', function () {
    Storage::fake('local');

    $user = User::factory()->create();
    $this->actingAs($user);

    $vacancy = JobVacancies::factory()->create(['title' => 'Accounting Staff']);
    JobCriterias::factory()->create([
        'job_vacancy_id' => $vacancy->id,
        'criteria' => 'Pendidikan minimal S1 Accounting',
        'point' => 100,
        'required' => true,
    ]);

    $target = Candidates::factory()->create([
        'name' => 'Sanremo Lontung',
        'email' => 'sanremo@gmail.com',
    ]);

    $duplicate = Candidates::factory()->create([
        'name' => 'Sanremo Lontung',
        'email' => 'sanremo.alt@gmail.com',
    ]);
    $app = Applications::factory()->create([
        'candidate_id' => $duplicate->id,
        'job_vacant_id' => $vacancy->id,
    ]);

    Storage::disk('local')->put('cvs/sanremo.txt', "Sanremo Lontung\nEmail: sanremo@gmail.com\nPendidikan:\nS1 Akuntansi - Universitas Indonesia (2018 - 2022)");
    CandidateDocuments::create([
        'candidate_id' => $duplicate->id,
        'type' => 'cv',
        'filename' => 'sanremo.txt',
        'file_path' => 'cvs/sanremo.txt',
    ]);

    Livewire::test(EditCandidates::class, ['record' => $duplicate->getRouteKey()])
        ->callAction('parseCv')
        ->assertRedirect(CandidatesResource::getUrl('edit', ['record' => $target]));

    expect(Candidates::count())->toBe(1);
    expect($app->fresh()->candidate_id)->toBe($target->id);
    expect($app->fresh()->score?->total_scores)->toBe(100);
});
