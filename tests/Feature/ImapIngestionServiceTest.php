<?php

use App\Jobs\ParseAndScoreCvJob;
use App\Models\Applications;
use App\Models\CandidateDocuments;
use App\Models\Candidates;
use App\Models\EmailIngestionLogs;
use App\Models\JobVacancies;
use App\Services\ImapIngestionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Webklex\PHPIMAP\Address;
use Webklex\PHPIMAP\Attachment;
use Webklex\PHPIMAP\Attribute;
use Webklex\PHPIMAP\Message;
use Webklex\PHPIMAP\Support\AttachmentCollection;

uses(RefreshDatabase::class);

test('parseEmailMessage correctly extracts candidate details from SEEK Jobstreet email format', function () {
    $service = new ImapIngestionService;

    $mockMessage = Mockery::mock(Message::class);
    $mockMessage->shouldReceive('hasTextBody')->andReturn(true);
    $mockMessage->shouldReceive('getTextBody')->andReturn(
        "Kandidat baru melamar lowongan Anda!\n\n".
        "Nama\nFriska Aulia (melalui SEEK)\n\n".
        "Email\nfriska.aulia@gmail.com\n\n".
        "Telepon\n+62 812-3456-7890\n\n".
        'Melamar untuk posisi E-Commerce Specialist di PT Danpac Pharma.'
    );
    $mockMessage->shouldReceive('getSubject')->andReturn('Lamaran baru untuk posisi E-Commerce Specialist');

    $fromAddress = new Address((object) [
        'mail' => 'noreply@employer.seek.com',
        'personal' => 'Friska Aulia melalui SEEK',
    ]);
    $mockMessage->shouldReceive('getFrom')->andReturn([$fromAddress]);

    $data = $service->parseEmailMessage($mockMessage);

    expect($data['candidate_name'])->toBe('Friska Aulia');
    expect($data['candidate_email'])->toBe('friska.aulia@gmail.com');
    expect($data['candidate_phone'])->toBe('+62 812-3456-7890');
    expect($data['job_title'])->toContain('E-Commerce Specialist');
    expect($data['source'])->toBe('Email / Jobstreet');
});

test('parseEmailMessage correctly extracts candidate details from direct applicant email', function () {
    $service = new ImapIngestionService;

    $mockMessage = Mockery::mock(Message::class);
    $mockMessage->shouldReceive('hasTextBody')->andReturn(true);
    $mockMessage->shouldReceive('getTextBody')->andReturn(
        "Halo HRD Danpac Pharma,\n\n".
        "Saya bermaksud melamar pekerjaan di perusahaan Bapak/Ibu.\n".
        "Nomor HP / WhatsApp: 085712345678\n\n".
        'Terlampir curriculum vitae saya.'
    );
    $mockMessage->shouldReceive('getSubject')->andReturn('Lamaran Pekerjaan: Graphic Designer - Hendra Pratama');

    $fromAddress = new Address((object) [
        'mail' => 'hendra.pratama@gmail.com',
        'personal' => 'Hendra Pratama',
    ]);
    $mockMessage->shouldReceive('getFrom')->andReturn([$fromAddress]);

    $data = $service->parseEmailMessage($mockMessage);

    expect($data['candidate_name'])->toBe('Hendra Pratama');
    expect($data['candidate_email'])->toBe('hendra.pratama@gmail.com');
    expect($data['candidate_phone'])->toBe('085712345678');
    expect($data['job_title'])->toContain('Graphic Designer');
    expect($data['source'])->toBe('Email / Direct');
});

test('resolveJobVacancy matches exact and normalized job vacancy titles', function () {
    $service = new ImapIngestionService;

    $vacancy = JobVacancies::factory()->create([
        'title' => 'Ecommerce Specialist',
    ]);

    // Exact or substring match
    expect($service->resolveJobVacancy('Ecommerce Specialist'))->toBe($vacancy->id);

    // Normalized match (with hyphen)
    expect($service->resolveJobVacancy('E-Commerce Specialist'))->toBe($vacancy->id);

    // Unknown title returns 0
    expect($service->resolveJobVacancy('Astronaut Captain'))->toBe(0);
    expect($service->resolveJobVacancy(null))->toBe(0);
});

test('resolveZipAttachment extracts primary PDF from ZIP archive content', function () {
    $service = new ImapIngestionService;

    // Create a real in-memory/temp zip file with a PDF inside
    $zipPath = tempnam(sys_get_temp_dir(), 'test_zip_');
    $zip = new ZipArchive;
    $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('cv_document.pdf', '%PDF-1.4 sample pdf content');
    $zip->addFromString('photo.png', 'image png binary');
    $zip->close();

    $zipContent = file_get_contents($zipPath);
    @unlink($zipPath);

    $result = $service->resolveZipAttachment($zipContent);

    expect($result)->not->toBeNull();
    expect($result['extension'])->toBe('pdf');
    expect($result['original_name'])->toBe('cv_document.pdf');
    expect($result['content'])->toBe('%PDF-1.4 sample pdf content');
});

test('processMessage ingests candidate, creates application and documents, and dispatches scoring job', function () {
    Storage::fake('public');
    Storage::fake('local');
    Queue::fake();

    $vacancy = JobVacancies::factory()->create([
        'title' => 'IT Programmer',
    ]);

    $service = new ImapIngestionService;

    // Mock attachment
    $mockAttachment = Mockery::mock(Attachment::class);
    $mockAttachment->shouldReceive('getName')->andReturn('cv_ahmad.pdf');
    $mockAttachment->shouldReceive('getExtension')->andReturn('pdf');
    $mockAttachment->shouldReceive('getContent')->andReturn('%PDF-1.4 sample cv content');

    $attCollection = new AttachmentCollection([$mockAttachment]);

    // Mock Message
    $mockMessage = Mockery::mock(Message::class);
    $mockMessage->shouldReceive('getMessageId')->andReturn(new Attribute('message_id', '<msg-12345@domain.com>'));
    $mockMessage->shouldReceive('getUid')->andReturn(101);
    $mockMessage->shouldReceive('getSubject')->andReturn('Lamaran Baru untuk posisi IT Programmer');
    $mockMessage->shouldReceive('hasTextBody')->andReturn(true);
    $mockMessage->shouldReceive('getTextBody')->andReturn(
        "Nama\nAhmad Fauzi\n\nEmail\nahmad.fauzi@example.com\n\nTelepon\n081299998888\n\nPosisi\nIT Programmer"
    );

    $fromAddress = new Address((object) [
        'mail' => 'noreply@employer.seek.com',
        'personal' => 'Ahmad Fauzi via SEEK',
    ]);
    $mockMessage->shouldReceive('getFrom')->andReturn([$fromAddress]);
    $mockMessage->shouldReceive('getAttachments')->andReturn($attCollection);
    $mockMessage->shouldReceive('setFlag')->with(['Seen'])->once();

    $stats = [
        'total_checked' => 1,
        'created_count' => 0,
        'skipped_count' => 0,
        'failed_count' => 0,
    ];

    $service->processMessage($mockMessage, $stats, false);

    expect($stats['created_count'])->toBe(1);
    expect($stats['skipped_count'])->toBe(0);

    // Verify Candidate
    $candidate = Candidates::where('email', 'ahmad.fauzi@example.com')->first();
    expect($candidate)->not->toBeNull();
    expect($candidate->name)->toBe('Ahmad Fauzi');
    expect($candidate->phone)->toBe('081299998888');

    // Verify Application
    $application = Applications::where('candidate_id', $candidate->id)->first();
    expect($application)->not->toBeNull();
    expect($application->job_vacant_id)->toBe($vacancy->id);
    expect($application->source)->toBe('Email / Jobstreet');

    // Verify CandidateDocuments
    $document = CandidateDocuments::where('candidate_id', $candidate->id)->first();
    expect($document)->not->toBeNull();
    expect($document->type)->toBe('cv');
    Storage::disk('public')->assertExists($document->file_path);
    Storage::disk('local')->assertExists($document->file_path);

    // Verify EmailIngestionLogs
    $log = EmailIngestionLogs::where('message_id', 'msg-12345@domain.com')->first();
    expect($log)->not->toBeNull();
    expect($log->status)->toBe('success');
    expect($log->application_id)->toBe($application->id);

    // Verify Queue Job Dispatched
    Queue::assertPushed(ParseAndScoreCvJob::class, function ($job) use ($application) {
        return $job->applicationId === $application->id;
    });

    // Verify Idempotency on second run
    $statsSecondRun = [
        'total_checked' => 1,
        'created_count' => 0,
        'skipped_count' => 0,
        'failed_count' => 0,
    ];
    $mockMessage->shouldReceive('setFlag')->with(['Seen'])->once();
    $service->processMessage($mockMessage, $statsSecondRun, false);

    expect($statsSecondRun['created_count'])->toBe(0);
    expect($statsSecondRun['skipped_count'])->toBe(1);
    expect(Applications::where('candidate_id', $candidate->id)->count())->toBe(1);
});

test('processMessage ingests Jobstreet applicant without CV attachment and does not generate profile document', function () {
    Storage::fake('public');
    Storage::fake('local');
    Queue::fake();

    $vacancy = JobVacancies::factory()->create([
        'title' => 'Sales Farmasi / Medical Representative',
    ]);

    $service = new ImapIngestionService;

    // Mock Message without attachments
    $mockMessage = Mockery::mock(Message::class);
    $mockMessage->shouldReceive('getMessageId')->andReturn(new Attribute('message_id', '<seek-no-doc-111@seek.com>'));
    $mockMessage->shouldReceive('getUid')->andReturn(303);
    $mockMessage->shouldReceive('getSubject')->andReturn('Lamaran diterima untuk Sales Farmasi / Medical Representative (Tegal)');
    $mockMessage->shouldReceive('hasTextBody')->andReturn(true);
    $mockMessage->shouldReceive('getTextBody')->andReturn(
        "Detail kandidat\nNama\nCindyka Ardelia\nEmail\ncindykardelia@gmail.com\nTelepon\n+62 88291530706\nJabatan terakhir\nMagang DPPKBP2PA\nPerusahaan\nKota Tegal"
    );

    $fromAddress = new Address((object) [
        'mail' => 'noreply@employer.seek.com',
        'personal' => 'Cindyka Ardelia melalui SEEK',
    ]);
    $mockMessage->shouldReceive('getFrom')->andReturn([$fromAddress]);
    $mockMessage->shouldReceive('getAttachments')->andReturn(new AttachmentCollection([]));
    $mockMessage->shouldReceive('setFlag')->with(['Seen'])->once();

    $stats = [
        'total_checked' => 1,
        'created_count' => 0,
        'skipped_count' => 0,
        'failed_count' => 0,
    ];

    $service->processMessage($mockMessage, $stats, false);

    expect($stats['created_count'])->toBe(1);
    expect($stats['skipped_count'])->toBe(0);

    // Candidate must be created
    $candidate = Candidates::where('email', 'cindykardelia@gmail.com')->first();
    expect($candidate)->not->toBeNull();
    expect($candidate->name)->toBe('Cindyka Ardelia');
    expect($candidate->phone)->toBe('+62 88291530706');

    // Application must be created
    $application = Applications::where('candidate_id', $candidate->id)->first();
    expect($application)->not->toBeNull();
    expect($application->job_vacant_id)->toBe($vacancy->id);

    // NO document generated as user requested
    expect(CandidateDocuments::where('candidate_id', $candidate->id)->count())->toBe(0);

    // Job dispatched with raw text
    Queue::assertPushed(ParseAndScoreCvJob::class, function ($job) use ($application) {
        return $job->applicationId === $application->id && ! empty($job->rawCvText);
    });

    // Log recorded as success
    $log = EmailIngestionLogs::where('message_id', 'seek-no-doc-111@seek.com')->first();
    expect($log)->not->toBeNull();
    expect($log->status)->toBe('success');
});

test('processMessage skips non-recruitment emails like newsletters or internal notices', function () {
    $service = new ImapIngestionService;

    $mockMessage = Mockery::mock(Message::class);
    $mockMessage->shouldReceive('getMessageId')->andReturn(new Attribute('message_id', '<newsletter-999@spam.com>'));
    $mockMessage->shouldReceive('getUid')->andReturn(202);
    $mockMessage->shouldReceive('getSubject')->andReturn('[Allemployee] Ucapan Ulang Tahun');
    $fromAddress = new Address((object) [
        'mail' => 'hrd@danpacpharma.com',
        'personal' => 'HRD Danpac Pharma',
    ]);
    $mockMessage->shouldReceive('getFrom')->andReturn([$fromAddress]);
    $mockMessage->shouldReceive('hasTextBody')->andReturn(true);
    $mockMessage->shouldReceive('getTextBody')->andReturn('Selamat ulang tahun kepada seluruh karyawan yang berulang tahun bulan ini.');
    $mockMessage->shouldReceive('getAttachments')->andReturn(new AttachmentCollection([]));
    $mockMessage->shouldReceive('setFlag')->with(['Seen'])->once();

    $stats = [
        'total_checked' => 1,
        'created_count' => 0,
        'skipped_count' => 0,
        'failed_count' => 0,
    ];

    $service->processMessage($mockMessage, $stats, false);

    expect($stats['skipped_count'])->toBe(1);
    expect($stats['created_count'])->toBe(0);

    $log = EmailIngestionLogs::where('message_id', 'newsletter-999@spam.com')->first();
    expect($log)->not->toBeNull();
    expect($log->status)->toBe('skipped');
    expect($log->reason)->toContain('Not a recruitment application email');
});

test('fetch imap applications artisan command executes successfully', function () {
    $this->artisan('app:fetch-imap-applications', ['--dry-run' => true])
        ->expectsOutputToContain('server IMAP')
        ->assertExitCode(0);
});
