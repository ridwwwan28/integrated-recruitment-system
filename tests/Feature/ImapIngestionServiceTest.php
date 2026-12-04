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
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use Webklex\IMAP\Facades\Client;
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
    expect($data['source'])->toBe('Jobstreet');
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
    expect($data['source'])->toBe('Email');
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
    $mockMessage->shouldNotReceive('setFlag');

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
    expect($application->source)->toBe('Jobstreet');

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
    $mockMessage->shouldNotReceive('setFlag');
    $service->processMessage($mockMessage, $statsSecondRun, false);

    expect($statsSecondRun['created_count'])->toBe(0);
    expect($statsSecondRun['skipped_count'])->toBe(1);
    expect(Applications::where('candidate_id', $candidate->id)->count())->toBe(1);
});

test('processMessage skips Jobstreet applicant without CV attachment', function () {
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
    $mockMessage->shouldNotReceive('setFlag');

    $stats = [
        'total_checked' => 1,
        'created_count' => 0,
        'skipped_count' => 0,
        'failed_count' => 0,
    ];

    $service->processMessage($mockMessage, $stats, false);

    expect($stats['created_count'])->toBe(0);
    expect($stats['skipped_count'])->toBe(1);

    expect(Candidates::where('email', 'cindykardelia@gmail.com')->exists())->toBeFalse();
    expect(Applications::count())->toBe(0);
    Queue::assertNothingPushed();

    $log = EmailIngestionLogs::where('message_id', 'seek-no-doc-111@seek.com')->first();
    expect($log)->not->toBeNull();
    expect($log->status)->toBe('skipped');
    expect($log->reason)->toContain('no valid CV attachment');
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
    $mockMessage->shouldNotReceive('setFlag');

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

test('resolveEmailSource accurately classifies recruitment email sources', function () {
    $service = new ImapIngestionService;

    // Website Danpac
    expect($service->resolveEmailSource('no-reply@danpac.co.id', 'Danpac Website', 'Career Submission'))->toBe('Website');
    expect($service->resolveEmailSource('info@danpac.co.id', 'Danpac Admin', 'Career application - Admin'))->toBe('Website');
    expect($service->resolveEmailSource('user@gmail.com', 'Applicant', 'Career submission for Sales'))->toBe('Website');

    // Jobstreet / SEEK
    expect($service->resolveEmailSource('noreply@employer.seek.com', 'Candidate via SEEK', 'Lamaran baru'))->toBe('Jobstreet');
    expect($service->resolveEmailSource('notifications@jobstreet.com', 'Jobstreet', 'Application'))->toBe('Jobstreet');

    // LinkedIn
    expect($service->resolveEmailSource('job-notifications@linkedin.com', 'LinkedIn Jobs', 'New application'))->toBe('LinkedIn');
    expect($service->resolveEmailSource('applicant@gmail.com', 'John via LinkedIn', 'Application for Manager'))->toBe('LinkedIn');

    // Glints
    expect($service->resolveEmailSource('noreply@glints.com', 'Glints Talent', 'Kandidat Baru'))->toBe('Glints');
    expect($service->resolveEmailSource('applicant@gmail.com', 'Jane Doe', 'Lamaran via Glints - Accounting'))->toBe('Glints');

    // Email (Pelamar langsung via IMAP - semua email non-portal)
    expect($service->resolveEmailSource('budi@gmail.com', 'Budi Hartono', 'Lamaran Kerja Staff Logistik'))->toBe('Email');
    expect($service->resolveEmailSource('info@vendor.com', 'Vendor Notice', 'Informasi Jadwal Maintenance Server'))->toBe('Email');
});

test('parseEmailMessage extracts candidate data from website career submission email without using bot email', function () {
    $service = new ImapIngestionService;

    $mockMessage = Mockery::mock(Message::class);
    $mockMessage->shouldReceive('hasTextBody')->andReturn(true);
    $mockMessage->shouldReceive('getTextBody')->andReturn(
        "Career Submission dari Website Danpac:\n\n".
        "Nama Lengkap: Budi Santoso\n".
        "Email: budi.santoso@gmail.com\n".
        "Nomor Telepon: 081234567890\n".
        "Posisi yang dilamar: Product Executive\n\n".
        'Pesan: Saya sangat tertarik untuk berkontribusi di PT Danpac Pharma.'
    );
    $mockMessage->shouldReceive('getSubject')->andReturn('Career Submission - Product Executive - Budi Santoso');

    $fromAddress = new Address((object) [
        'mail' => 'no-reply@danpac.co.id',
        'personal' => 'Danpac Career Web',
    ]);
    $mockMessage->shouldReceive('getFrom')->andReturn([$fromAddress]);

    $data = $service->parseEmailMessage($mockMessage);

    expect($data['source'])->toBe('Website');
    expect($data['candidate_name'])->toBe('Budi Santoso');
    expect($data['candidate_email'])->toBe('budi.santoso@gmail.com');
    expect($data['candidate_email'])->not->toBe('no-reply@danpac.co.id');
    expect($data['candidate_phone'])->toBe('081234567890');
    expect($data['job_title'])->toBe('Product Executive');
});

test('processMessage ingests website career submission with CV attachment', function () {
    Storage::fake('public');
    Storage::fake('local');
    Queue::fake();

    $vacancy = JobVacancies::factory()->create([
        'title' => 'Product Executive',
    ]);

    $service = new ImapIngestionService;

    $mockAttachment = Mockery::mock(Attachment::class);
    $mockAttachment->shouldReceive('getName')->andReturn('cv_budi_santoso.pdf');
    $mockAttachment->shouldReceive('getExtension')->andReturn('pdf');
    $mockAttachment->shouldReceive('getContent')->andReturn('%PDF-1.4 sample website candidate cv');

    $attCollection = new AttachmentCollection([$mockAttachment]);

    $mockMessage = Mockery::mock(Message::class);
    $mockMessage->shouldReceive('getMessageId')->andReturn(new Attribute('message_id', '<web-career-9988@danpac.co.id>'));
    $mockMessage->shouldReceive('getUid')->andReturn(808);
    $mockMessage->shouldReceive('getSubject')->andReturn('Career Submission - Product Executive');
    $mockMessage->shouldReceive('hasTextBody')->andReturn(true);
    $mockMessage->shouldReceive('getTextBody')->andReturn(
        "Website Submission Details\n".
        "Nama Lengkap: Budi Santoso\n".
        "Email: budi.santoso@gmail.com\n".
        "Nomor Telepon: 081234567890\n".
        'Posisi yang dilamar: Product Executive'
    );

    $fromAddress = new Address((object) [
        'mail' => 'no-reply@danpac.co.id',
        'personal' => 'Danpac Webmaster',
    ]);
    $mockMessage->shouldReceive('getFrom')->andReturn([$fromAddress]);
    $mockMessage->shouldReceive('getAttachments')->andReturn($attCollection);
    $mockMessage->shouldNotReceive('setFlag');

    $stats = [
        'total_checked' => 1,
        'created_count' => 0,
        'skipped_count' => 0,
        'failed_count' => 0,
    ];

    $service->processMessage($mockMessage, $stats, false);

    expect($stats['created_count'])->toBe(1);
    expect($stats['skipped_count'])->toBe(0);

    $candidate = Candidates::where('email', 'budi.santoso@gmail.com')->first();
    expect($candidate)->not->toBeNull();
    expect($candidate->name)->toBe('Budi Santoso');
    expect($candidate->phone)->toBe('081234567890');

    $application = Applications::where('candidate_id', $candidate->id)->first();
    expect($application)->not->toBeNull();
    expect($application->job_vacant_id)->toBe($vacancy->id);
    expect($application->source)->toBe('Website');

    $doc = CandidateDocuments::where('candidate_id', $candidate->id)->first();
    expect($doc)->not->toBeNull();
    expect($doc->type)->toBe('cv');
    Storage::disk('public')->assertExists($doc->file_path);

    $log = EmailIngestionLogs::where('message_id', 'web-career-9988@danpac.co.id')->first();
    expect($log)->not->toBeNull();
    expect($log->status)->toBe('success');
    expect($log->candidate_email)->toBe('budi.santoso@gmail.com');

    Queue::assertPushed(ParseAndScoreCvJob::class, function ($job) use ($application) {
        return $job->applicationId === $application->id;
    });
});

test('processMessage skips website career submission when Position is NONE or placeholder', function () {
    $service = new ImapIngestionService;

    $mockMessage = Mockery::mock(Message::class);
    $mockMessage->shouldReceive('getMessageId')->andReturn(new Attribute('message_id', '<web-none-1122@danpac.co.id>'));
    $mockMessage->shouldReceive('getUid')->andReturn(909);
    $mockMessage->shouldReceive('getSubject')->andReturn('Career Submission');
    $mockMessage->shouldReceive('hasTextBody')->andReturn(true);
    $mockMessage->shouldReceive('getTextBody')->andReturn(
        "Hi Admin,\n\n".
        "There's a new Career Submission data, please check this out :\n\n".
        "Name : Dwi Aqil Andryan\n\n".
        "Email : dwiaqilandryan@gmail.com\n\n".
        "Pesan : saya siap berkontribusi\n\n".
        "Handphone : 081378623334\n\n".
        "Position : NONE\n\n".
        "Best Regards,\nCMS DANPAC"
    );

    $fromAddress = new Address((object) [
        'mail' => 'no-reply@danpac.co.id',
        'personal' => 'CMS DANPAC',
    ]);
    $mockMessage->shouldReceive('getFrom')->andReturn([$fromAddress]);
    $mockMessage->shouldNotReceive('setFlag');

    $stats = [
        'total_checked' => 1,
        'created_count' => 0,
        'skipped_count' => 0,
        'failed_count' => 0,
    ];

    $service->processMessage($mockMessage, $stats, false);

    expect($stats['skipped_count'])->toBe(1);
    expect($stats['created_count'])->toBe(0);

    expect(Candidates::where('email', 'dwiaqilandryan@gmail.com')->exists())->toBeFalse();

    $log = EmailIngestionLogs::where('message_id', 'web-none-1122@danpac.co.id')->first();
    expect($log)->not->toBeNull();
    expect($log->status)->toBe('skipped');
    expect($log->reason)->toContain('Position is invalid or empty');
});

test('fetch imap applications artisan command supports account and folder options', function () {
    $this->artisan('app:fetch-imap-applications', [
        '--account' => 'recruitment',
        '--folder' => 'Applications',
        '--dry-run' => true,
        '--limit' => 1,
    ])
        ->expectsOutputToContain("akun 'recruitment' folder 'Applications'")
        ->assertExitCode(0);
});

test('fetch imap applications artisan command supports all accounts processing', function () {
    $this->artisan('app:fetch-imap-applications', [
        '--account' => 'all',
        '--dry-run' => true,
        '--limit' => 1,
    ])
        ->expectsOutputToContain("akun 'recruitment'")
        ->expectsOutputToContain("akun 'ridwan'")
        ->assertExitCode(0);
});

test('fetch imap applications artisan command supports multi folder option', function () {
    $this->artisan('app:fetch-imap-applications', [
        '--account' => 'recruitment',
        '--folder' => 'Applications,INBOX',
        '--dry-run' => true,
        '--limit' => 1,
    ])
        ->expectsOutputToContain("akun 'recruitment' folder [Applications, INBOX]")
        ->assertExitCode(0);
});

test('extractJobTitleAndCandidateNameFromSubject parses lamaran, lowongan, and direct position formats', function () {
    $service = new ImapIngestionService;

    // Buat lowongan acuan di database untuk pengujian nama posisi langsung
    JobVacancies::factory()->create(['title' => 'Graphic Designer']);
    JobVacancies::factory()->create(['title' => 'Backend Developer']);

    // 1. Lamaran [Posisi] dengan kurung siku
    $res1 = $service->extractJobTitleAndCandidateNameFromSubject('Lamaran [Graphic Designer] - Budi Santoso');
    expect($res1['job_title'])->toBe('Graphic Designer');
    expect($res1['candidate_name'])->toBe('Budi Santoso');

    // 2. Lowongan [Posisi] dengan kurung siku
    $res2 = $service->extractJobTitleAndCandidateNameFromSubject('Lowongan [Backend Developer] - Siti Rahma');
    expect($res2['job_title'])->toBe('Backend Developer');
    expect($res2['candidate_name'])->toBe('Siti Rahma');

    // 3. Lowongan Posisi tanpa kurung siku
    $res3 = $service->extractJobTitleAndCandidateNameFromSubject('Lowongan Graphic Designer');
    expect($res3['job_title'])->toBe('Graphic Designer');

    // 4. Langsung posisi dalam kurung siku
    $res4 = $service->extractJobTitleAndCandidateNameFromSubject('[Graphic Designer] - Budi');
    expect($res4['job_title'])->toBe('Graphic Designer');
    expect($res4['candidate_name'])->toBe('Budi');

    // 5. Langsung nama posisi dengan pemisah strip: Posisi - Nama
    $res5 = $service->extractJobTitleAndCandidateNameFromSubject('Graphic Designer - Budi Santoso');
    expect($res5['job_title'])->toBe('Graphic Designer');
    expect($res5['candidate_name'])->toBe('Budi Santoso');

    // 6. Langsung nama posisi dengan pemisah strip: Nama - Posisi
    $res6 = $service->extractJobTitleAndCandidateNameFromSubject('Budi Santoso - Graphic Designer');
    expect($res6['job_title'])->toBe('Graphic Designer');
    expect($res6['candidate_name'])->toBe('Budi Santoso');

    // 7. Langsung nama posisi tunggal
    $res7 = $service->extractJobTitleAndCandidateNameFromSubject('Graphic Designer');
    expect($res7['job_title'])->toBe('Graphic Designer');
});

test('parseEmailMessage correctly extracts position, candidate name, and sets Email source for email applications', function () {
    $service = new ImapIngestionService;

    JobVacancies::factory()->create(['title' => 'Backend Developer']);

    $mockMessage = Mockery::mock(Message::class);
    $mockMessage->shouldReceive('hasTextBody')->andReturn(true);
    $mockMessage->shouldReceive('getTextBody')->andReturn(
        "Selamat siang,\n\n".
        "Berikut terlampir CV saya untuk posisi yang tertera pada subjek email.\n".
        "Nomor HP: 081299887766\n"
    );
    $mockMessage->shouldReceive('getSubject')->andReturn('Lowongan [Backend Developer] - Siti Rahma');

    $fromAddress = new Address((object) [
        'mail' => 'siti.rahma@yahoo.com',
        'personal' => '',
    ]);
    $mockMessage->shouldReceive('getFrom')->andReturn([$fromAddress]);

    $data = $service->parseEmailMessage($mockMessage);

    expect($data['source'])->toBe('Email');
    expect($data['job_title'])->toBe('Backend Developer');
    expect($data['candidate_name'])->toBe('Siti Rahma');
    expect($data['candidate_email'])->toBe('siti.rahma@yahoo.com');
    expect($data['candidate_phone'])->toBe('081299887766');
});

test('sanitizeCandidateName strips enclosing quotes but preserves internal apostrophes', function () {
    $service = new ImapIngestionService;

    expect($service->sanitizeCandidateName('"Yustina Magdalena"'))->toBe('Yustina Magdalena');
    expect($service->sanitizeCandidateName("'DEVI INDAH'"))->toBe('DEVI INDAH');
    expect($service->sanitizeCandidateName('“Budi Santoso”'))->toBe('Budi Santoso');
    expect($service->sanitizeCandidateName('‘Ayu MJ’'))->toBe('Ayu MJ');
    expect($service->sanitizeCandidateName('\"Hendra Pratama\"'))->toBe('Hendra Pratama');
    expect($service->sanitizeCandidateName('"Vic\' FT"'))->toBe("Vic' FT");
    expect($service->sanitizeCandidateName("Caesario Mi'radz"))->toBe("Caesario Mi'radz");
});

test('processMessage strips enclosing quotes from candidate name in header and assigns Email source', function () {
    Queue::fake();
    Storage::fake('local');
    Storage::fake('public');

    $service = new ImapIngestionService;

    $mockMessage = Mockery::mock(Message::class);
    $mockMessage->shouldReceive('getMessageId')->andReturn(new Attribute('message_id', '<quotes-candidate-test@example.com>'));
    $mockMessage->shouldReceive('getUid')->andReturn(334);
    $mockMessage->shouldReceive('getSubject')->andReturn('Lamaran Pekerjaan: Graphic Designer');
    $fromAddress = new Address((object) [
        'mail' => 'quotes.test@example.com',
        'personal' => '"Yustina Magdalena"',
    ]);
    $mockMessage->shouldReceive('getFrom')->andReturn([$fromAddress]);
    $mockMessage->shouldReceive('hasTextBody')->andReturn(true);
    $mockMessage->shouldReceive('getTextBody')->andReturn('Halo HRD, terlampir CV saya.');

    $mockAttachment = Mockery::mock(Attachment::class);
    $mockAttachment->shouldReceive('getName')->andReturn('CV_Yustina.pdf');
    $mockAttachment->shouldReceive('getExtension')->andReturn('pdf');
    $mockAttachment->shouldReceive('getContent')->andReturn('%PDF-1.4 mock pdf content');
    $mockMessage->shouldReceive('getAttachments')->andReturn(new AttachmentCollection([$mockAttachment]));
    $mockMessage->shouldNotReceive('setFlag');

    $stats = [
        'total_checked' => 1,
        'created_count' => 0,
        'skipped_count' => 0,
        'failed_count' => 0,
    ];

    $service->processMessage($mockMessage, $stats, false);

    expect($stats['created_count'])->toBe(1);

    $candidate = Candidates::where('email', 'quotes.test@example.com')->first();
    expect($candidate)->not->toBeNull();
    expect($candidate->name)->toBe('Yustina Magdalena');

    $app = Applications::where('candidate_id', $candidate->id)->first();
    expect($app)->not->toBeNull();
    expect($app->source)->toBe('Email');
});

test('processMessage ingests email with CV attachment and arbitrary subject as Email source', function () {
    $service = new ImapIngestionService;

    $mockMessage = Mockery::mock(Message::class);
    $mockMessage->shouldReceive('getMessageId')->andReturn(new Attribute('message_id', '<account-rec-test@example.com>'));
    $mockMessage->shouldReceive('getUid')->andReturn(335);
    $mockMessage->shouldReceive('getSubject')->andReturn('Account Receivable');
    $fromAddress = new Address((object) [
        'mail' => 'ayu.mj@example.com',
        'personal' => '"Ayu MJ"',
    ]);
    $mockMessage->shouldReceive('getFrom')->andReturn([$fromAddress]);
    $mockMessage->shouldReceive('hasTextBody')->andReturn(true);
    $mockMessage->shouldReceive('getTextBody')->andReturn('Dear HRD, please find my attached CV.');

    $mockAttachment = Mockery::mock(Attachment::class);
    $mockAttachment->shouldReceive('getName')->andReturn('CV_Ayu_MJ.pdf');
    $mockAttachment->shouldReceive('getExtension')->andReturn('pdf');
    $mockAttachment->shouldReceive('getContent')->andReturn('%PDF-1.4 mock pdf content');

    $mockMessage->shouldReceive('getAttachments')->andReturn(new AttachmentCollection([$mockAttachment]));
    $mockMessage->shouldNotReceive('setFlag');

    $stats = [
        'total_checked' => 1,
        'created_count' => 0,
        'skipped_count' => 0,
        'failed_count' => 0,
    ];

    $service->processMessage($mockMessage, $stats, false);

    expect($stats['created_count'])->toBe(1);

    $candidate = Candidates::where('email', 'ayu.mj@example.com')->first();
    expect($candidate)->not->toBeNull();
    expect($candidate->name)->toBe('Ayu Mj');

    $app = Applications::where('candidate_id', $candidate->id)->first();
    expect($app)->not->toBeNull();
    expect($app->source)->toBe('Email');
});

test('processMessage does not mark email as Seen when mark_as_seen config is false', function () {
    Queue::fake();
    Storage::fake('local');
    Storage::fake('public');
    config(['imap.options.mark_as_seen' => false]);
    $service = new ImapIngestionService;

    $mockMessage = Mockery::mock(Message::class);
    $mockMessage->shouldReceive('getMessageId')->andReturn(new Attribute('message_id', '<unseen-test@example.com>'));
    $mockMessage->shouldReceive('getUid')->andReturn(771);
    $mockMessage->shouldReceive('getSubject')->andReturn('Lamaran Kerja: Staff Admin');
    $fromAddress = new Address((object) [
        'mail' => 'budi.unseen@example.com',
        'personal' => 'Budi Unseen',
    ]);
    $mockMessage->shouldReceive('getFrom')->andReturn([$fromAddress]);
    $mockMessage->shouldReceive('hasTextBody')->andReturn(true);
    $mockMessage->shouldReceive('getTextBody')->andReturn('Halo HRD, terlampir lamaran saya.');

    $mockAttachment = Mockery::mock(Attachment::class);
    $mockAttachment->shouldReceive('getName')->andReturn('CV_Budi_Unseen.pdf');
    $mockAttachment->shouldReceive('getExtension')->andReturn('pdf');
    $mockAttachment->shouldReceive('getContent')->andReturn('%PDF-1.4 mock pdf content');
    $mockMessage->shouldReceive('getAttachments')->andReturn(new AttachmentCollection([$mockAttachment]));
    $mockMessage->shouldNotReceive('setFlag');

    $stats = [
        'total_checked' => 1,
        'created_count' => 0,
        'skipped_count' => 0,
        'failed_count' => 0,
    ];

    $service->processMessage($mockMessage, $stats, false, 'recruitment', 'Applications');

    expect($stats['created_count'])->toBe(1);
    $log = EmailIngestionLogs::where('message_id', 'unseen-test@example.com')->first();
    expect($log)->not->toBeNull();
    expect($log->account)->toBe('recruitment');
    expect($log->folder)->toBe('Applications');
});

test('processMessage marks email as Seen when mark_as_seen config is true', function () {
    Queue::fake();
    Storage::fake('local');
    Storage::fake('public');
    config(['imap.options.mark_as_seen' => true]);
    $service = new ImapIngestionService;

    $mockMessage = Mockery::mock(Message::class);
    $mockMessage->shouldReceive('getMessageId')->andReturn(new Attribute('message_id', '<seen-test@example.com>'));
    $mockMessage->shouldReceive('getUid')->andReturn(772);
    $mockMessage->shouldReceive('getSubject')->andReturn('Lamaran Kerja: Staff Gudang');
    $fromAddress = new Address((object) [
        'mail' => 'andi.seen@example.com',
        'personal' => 'Andi Seen',
    ]);
    $mockMessage->shouldReceive('getFrom')->andReturn([$fromAddress]);
    $mockMessage->shouldReceive('hasTextBody')->andReturn(true);
    $mockMessage->shouldReceive('getTextBody')->andReturn('Halo HRD, saya melamar staf gudang.');

    $mockAttachment = Mockery::mock(Attachment::class);
    $mockAttachment->shouldReceive('getName')->andReturn('CV_Andi_Seen.pdf');
    $mockAttachment->shouldReceive('getExtension')->andReturn('pdf');
    $mockAttachment->shouldReceive('getContent')->andReturn('%PDF-1.4 mock pdf content');
    $mockMessage->shouldReceive('getAttachments')->andReturn(new AttachmentCollection([$mockAttachment]));
    $mockMessage->shouldReceive('setFlag')->with(['Seen'])->once();

    $stats = [
        'total_checked' => 1,
        'created_count' => 0,
        'skipped_count' => 0,
        'failed_count' => 0,
    ];

    $service->processMessage($mockMessage, $stats, false, 'recruitment', 'Applications');

    expect($stats['created_count'])->toBe(1);
});

test('fetchAndIngest filters out UIDs that already exist in email_ingestion_logs', function () {
    EmailIngestionLogs::create([
        'message_id' => '<already-ingested@example.com>',
        'message_uid' => 5001,
        'account' => 'recruitment',
        'folder' => 'INBOX',
        'status' => 'success',
    ]);

    $mockQuery = Mockery::mock();
    $mockQuery->shouldReceive('whereUnseen')->andReturnSelf();
    $mockQuery->shouldReceive('search')->andReturn(collect([5001]));

    $mockFolder = Mockery::mock();
    $mockFolder->shouldReceive('query')->andReturn($mockQuery);

    $mockClient = Mockery::mock();
    $mockClient->shouldReceive('connect')->andReturnSelf();
    $mockClient->shouldReceive('getFolder')->with('INBOX')->andReturn($mockFolder);
    $mockClient->shouldReceive('disconnect')->andReturnSelf();

    Client::shouldReceive('account')
        ->with('recruitment')
        ->andReturn($mockClient);

    $service = new ImapIngestionService;
    $stats = $service->fetchAndIngest(10, true, false, 'recruitment', ['INBOX']);

    expect($stats['total_checked'])->toBe(0);
    expect($stats['created_count'])->toBe(0);
});

test('processMessage skips internal Danpac Pharma emails even when carrying PDF attachments', function () {
    $service = new ImapIngestionService;

    $internalEmails = [
        ['id' => '<seragam@danpacpharma.com>', 'uid' => 8001, 'mail' => 'ratih@danpacpharma.com', 'subject' => 'RE: List Seragam (November 2026)'],
        ['id' => '<absensi@danpacpharma.com>', 'uid' => 8002, 'mail' => 'hrd@danpacpharma.com', 'subject' => '[Allemployee] Reminder Absensi Kehadiran, Cuti, Lembur dalam HRIS Talenta'],
        ['id' => '<status@danpacpharma.com>', 'uid' => 8003, 'mail' => 'deva@danpacpharma.com', 'subject' => 'PERUBAHAN STATUS KARYAWAN'],
        ['id' => '<welcome@danpacpharma.com>', 'uid' => 8004, 'mail' => 'wahyu@danpacpharma.com', 'subject' => 'RE: Welcoming Letter'],
    ];

    $stats = ['total_checked' => 4, 'created_count' => 0, 'skipped_count' => 0, 'failed_count' => 0];

    foreach ($internalEmails as $item) {
        $mockMessage = Mockery::mock(Message::class);
        $mockMessage->shouldReceive('getMessageId')->andReturn(new Attribute('message_id', $item['id']));
        $mockMessage->shouldReceive('getUid')->andReturn($item['uid']);
        $mockMessage->shouldReceive('getSubject')->andReturn($item['subject']);
        $mockMessage->shouldReceive('getFrom')->andReturn([new Address((object) ['mail' => $item['mail'], 'personal' => 'Internal Danpac'])]);
        $mockMessage->shouldReceive('hasTextBody')->andReturn(true);
        $mockMessage->shouldReceive('getTextBody')->andReturn('Terlampir dokumen internal.');

        $att = Mockery::mock(Attachment::class);
        $att->shouldReceive('getName')->andReturn('Dokumen.pdf');
        $att->shouldReceive('getExtension')->andReturn('pdf');
        $att->shouldReceive('getContent')->andReturn('%PDF-1.4 mock');
        $mockMessage->shouldReceive('getAttachments')->andReturn(new AttachmentCollection([$att]));

        $service->processMessage($mockMessage, $stats, false);
    }

    expect($stats['skipped_count'])->toBe(4);
    expect($stats['created_count'])->toBe(0);
    expect(Candidates::count())->toBe(0);
    expect(Applications::count())->toBe(0);
    expect(EmailIngestionLogs::where('status', 'skipped')->count())->toBe(4);
});

test('processMessage skips reply threads, vendor invitations, and automated non-portal emails with attachments', function () {
    $service = new ImapIngestionService;

    $nonApplicants = [
        ['id' => '<psikotest@gmail.com>', 'uid' => 8010, 'mail' => 'wardoyoashi3@gmail.com', 'subject' => 'Re: Psikotest & Kelengkapan Dokumen'],
        ['id' => '<kerjasama@biznesia.com>', 'uid' => 8011, 'mail' => 'partnership@biznesia.com', 'subject' => 'Undangan Kerja Sama Penempatan Siswa Magang Talenesia'],
        ['id' => '<meeting@elabram.com>', 'uid' => 8012, 'mail' => 'taufiiqul.hakim@elabram.com', 'subject' => '[Meeting Invitations] Elabram Systems HR Outsourcing & Headhunter Services'],
        ['id' => '<noreply@vendor.com>', 'uid' => 8013, 'mail' => 'noreply@vendor.com', 'subject' => 'Monthly Billing Summary'],
    ];

    $stats = ['total_checked' => 4, 'created_count' => 0, 'skipped_count' => 0, 'failed_count' => 0];

    foreach ($nonApplicants as $item) {
        $mockMessage = Mockery::mock(Message::class);
        $mockMessage->shouldReceive('getMessageId')->andReturn(new Attribute('message_id', $item['id']));
        $mockMessage->shouldReceive('getUid')->andReturn($item['uid']);
        $mockMessage->shouldReceive('getSubject')->andReturn($item['subject']);
        $mockMessage->shouldReceive('getFrom')->andReturn([new Address((object) ['mail' => $item['mail'], 'personal' => 'External Sender'])]);
        $mockMessage->shouldReceive('hasTextBody')->andReturn(true);
        $mockMessage->shouldReceive('getTextBody')->andReturn('Silakan periksa lampiran terlampir.');

        $att = Mockery::mock(Attachment::class);
        $att->shouldReceive('getName')->andReturn('Attachment.pdf');
        $att->shouldReceive('getExtension')->andReturn('pdf');
        $att->shouldReceive('getContent')->andReturn('%PDF-1.4 mock');
        $mockMessage->shouldReceive('getAttachments')->andReturn(new AttachmentCollection([$att]));

        $service->processMessage($mockMessage, $stats, false);
    }

    expect($stats['skipped_count'])->toBe(4);
    expect($stats['created_count'])->toBe(0);
    expect(Candidates::count())->toBe(0);
    expect(Applications::count())->toBe(0);
});

test('processMessage still ingests valid applicant emails with short location or position subjects when CV is attached', function () {
    Queue::fake();
    Storage::fake('local');
    Storage::fake('public');

    $service = new ImapIngestionService;

    $mockMessage = Mockery::mock(Message::class);
    $mockMessage->shouldReceive('getMessageId')->andReturn(new Attribute('message_id', '<valid-me-bandung@gmail.com>'));
    $mockMessage->shouldReceive('getUid')->andReturn(8020);
    $mockMessage->shouldReceive('getSubject')->andReturn('ME - Bandung');
    $mockMessage->shouldReceive('getFrom')->andReturn([new Address((object) ['mail' => 'pelamar.asli@gmail.com', 'personal' => 'Endang Nugraha'])]);
    $mockMessage->shouldReceive('hasTextBody')->andReturn(true);
    $mockMessage->shouldReceive('getTextBody')->andReturn('Dengan hormat, bersama ini saya melampirkan CV saya.');

    $att = Mockery::mock(Attachment::class);
    $att->shouldReceive('getName')->andReturn('CV_Endang_Nugraha.pdf');
    $att->shouldReceive('getExtension')->andReturn('pdf');
    $att->shouldReceive('getContent')->andReturn('%PDF-1.4 mock');
    $mockMessage->shouldReceive('getAttachments')->andReturn(new AttachmentCollection([$att]));

    $stats = ['total_checked' => 1, 'created_count' => 0, 'skipped_count' => 0, 'failed_count' => 0];
    $service->processMessage($mockMessage, $stats, false);

    expect($stats['created_count'])->toBe(1);
    expect($stats['skipped_count'])->toBe(0);
    expect(Candidates::where('email', 'pelamar.asli@gmail.com')->exists())->toBeTrue();
});

test('processMessage skips direct Email and Website submissions without CV attachment', function () {
    Queue::fake();
    $service = new ImapIngestionService;

    // 1. Direct Email application without attachment
    $directMsg = Mockery::mock(Message::class);
    $directMsg->shouldReceive('getMessageId')->andReturn(new Attribute('message_id', '<direct-no-cv@gmail.com>'));
    $directMsg->shouldReceive('getUid')->andReturn(9001);
    $directMsg->shouldReceive('getSubject')->andReturn('Lamaran Social Media Specialist');
    $directMsg->shouldReceive('getFrom')->andReturn([new Address((object) ['mail' => 'fillagiani@gmail.com', 'personal' => 'Fila Giani'])]);
    $directMsg->shouldReceive('hasTextBody')->andReturn(true);
    $directMsg->shouldReceive('getTextBody')->andReturn('Halo HRD, saya ingin melamar posisi Social Media Specialist.');
    $directMsg->shouldReceive('getAttachments')->andReturn(new AttachmentCollection([]));

    // 2. Website submission with valid position but without attachment
    $webMsg = Mockery::mock(Message::class);
    $webMsg->shouldReceive('getMessageId')->andReturn(new Attribute('message_id', '<website-no-cv@danpac.co.id>'));
    $webMsg->shouldReceive('getUid')->andReturn(9002);
    $webMsg->shouldReceive('getSubject')->andReturn('Career Submission');
    $webMsg->shouldReceive('getFrom')->andReturn([new Address((object) ['mail' => 'no-reply@danpac.co.id', 'personal' => 'CMS DANPAC'])]);
    $webMsg->shouldReceive('hasTextBody')->andReturn(true);
    $webMsg->shouldReceive('getTextBody')->andReturn("Name : Budi Tanpa CV\nEmail : budi.tanpacv@gmail.com\nHandphone : 08123456789\nPosition : Product Executive");
    $webMsg->shouldReceive('getAttachments')->andReturn(new AttachmentCollection([]));

    $stats = ['total_checked' => 2, 'created_count' => 0, 'skipped_count' => 0, 'failed_count' => 0];
    $service->processMessage($directMsg, $stats, false);
    $service->processMessage($webMsg, $stats, false);

    expect($stats['skipped_count'])->toBe(2);
    expect($stats['created_count'])->toBe(0);
    expect(Candidates::count())->toBe(0);
    expect(Applications::count())->toBe(0);
    Queue::assertNothingPushed();

    $directLog = EmailIngestionLogs::where('message_id', 'direct-no-cv@gmail.com')->first();
    $webLog = EmailIngestionLogs::where('message_id', 'website-no-cv@danpac.co.id')->first();
    expect($directLog?->status)->toBe('skipped');
    expect($directLog?->reason)->toContain('no valid CV attachment');
    expect($webLog?->status)->toBe('skipped');
    expect($webLog?->reason)->toContain('no valid CV attachment');
});

test('processMessage skips email carrying only non-CV inline image attachment', function () {
    $service = new ImapIngestionService;

    $mockMessage = Mockery::mock(Message::class);
    $mockMessage->shouldReceive('getMessageId')->andReturn(new Attribute('message_id', '<image-only@gmail.com>'));
    $mockMessage->shouldReceive('getUid')->andReturn(9003);
    $mockMessage->shouldReceive('getSubject')->andReturn('Lamaran Backend Developer');
    $mockMessage->shouldReceive('getFrom')->andReturn([new Address((object) ['mail' => 'img.only@gmail.com', 'personal' => 'Pelamar Signature'])]);
    $mockMessage->shouldReceive('hasTextBody')->andReturn(true);
    $mockMessage->shouldReceive('getTextBody')->andReturn('Halo HRD, saya melamar posisi Backend Developer.');

    $imgAtt = Mockery::mock(Attachment::class);
    $imgAtt->shouldReceive('getName')->andReturn('signature.png');
    $imgAtt->shouldReceive('getExtension')->andReturn('png');
    $mockMessage->shouldReceive('getAttachments')->andReturn(new AttachmentCollection([$imgAtt]));

    $stats = ['total_checked' => 1, 'created_count' => 0, 'skipped_count' => 0, 'failed_count' => 0];
    $service->processMessage($mockMessage, $stats, false);

    expect($stats['skipped_count'])->toBe(1);
    expect($stats['created_count'])->toBe(0);
    expect(Candidates::where('email', 'img.only@gmail.com')->exists())->toBeFalse();
});

test('extractCvAttachment selects CV PDF over preceding cover letter PDF and stores only the CV', function () {
    Storage::fake('public');
    Storage::fake('local');
    Queue::fake();

    JobVacancies::factory()->create(['title' => 'Accounting Staff', 'is_active' => true]);
    $service = new ImapIngestionService;

    $coverLetterAtt = Mockery::mock(Attachment::class);
    $coverLetterAtt->shouldReceive('getName')->andReturn('Surat Lamaran Kerja.pdf');
    $coverLetterAtt->shouldReceive('getExtension')->andReturn('pdf');
    $coverLetterAtt->shouldReceive('getContent')->andReturn('%PDF-1.4 cover letter');

    $cvAtt = Mockery::mock(Attachment::class);
    $cvAtt->shouldReceive('getName')->andReturn('CV_Budi_Santoso.pdf');
    $cvAtt->shouldReceive('getExtension')->andReturn('pdf');
    $cvAtt->shouldReceive('getContent')->andReturn('%PDF-1.4 actual cv');

    $message = Mockery::mock(Message::class);
    $message->shouldReceive('getMessageId')->andReturn(new Attribute('message_id', '<multi-att-1@gmail.com>'));
    $message->shouldReceive('getUid')->andReturn(9101);
    $message->shouldReceive('getSubject')->andReturn('Lamaran Accounting Staff');
    $message->shouldReceive('getFrom')->andReturn([new Address((object) ['mail' => 'budi.santoso@gmail.com', 'personal' => 'Budi Santoso'])]);
    $message->shouldReceive('hasTextBody')->andReturn(true);
    $message->shouldReceive('getTextBody')->andReturn('Halo HRD, terlampir surat lamaran dan CV saya.');
    $message->shouldReceive('getAttachments')->andReturn(new AttachmentCollection([$coverLetterAtt, $cvAtt]));

    $stats = ['total_checked' => 1, 'created_count' => 0, 'skipped_count' => 0, 'failed_count' => 0];
    $service->processMessage($message, $stats, false);

    expect($stats['created_count'])->toBe(1);
    $candidate = Candidates::where('email', 'budi.santoso@gmail.com')->first();
    expect($candidate)->not->toBeNull();
    expect(CandidateDocuments::where('candidate_id', $candidate->id)->count())->toBe(1);
    expect(CandidateDocuments::where('candidate_id', $candidate->id)->first()?->filename)->toBe('CV_Budi_Santoso.pdf');
});

test('extractCvAttachment selects CV DOCX over preceding cover letter PDF across formats', function () {
    $service = new ImapIngestionService;

    $coverLetterAtt = Mockery::mock(Attachment::class);
    $coverLetterAtt->shouldReceive('getName')->andReturn('Surat Lamaran Kerja.pdf');
    $coverLetterAtt->shouldReceive('getExtension')->andReturn('pdf');
    $coverLetterAtt->shouldReceive('getContent')->andReturn('%PDF-1.4 cover letter');

    $cvAtt = Mockery::mock(Attachment::class);
    $cvAtt->shouldReceive('getName')->andReturn('CV_Siti_Rahma.docx');
    $cvAtt->shouldReceive('getExtension')->andReturn('docx');
    $cvAtt->shouldReceive('getContent')->andReturn('dummy docx content');

    $message = Mockery::mock(Message::class);
    $message->shouldReceive('getAttachments')->andReturn(new AttachmentCollection([$coverLetterAtt, $cvAtt]));

    $chosen = $service->extractCvAttachment($message);

    expect($chosen)->not->toBeNull()
        ->and($chosen['original_name'])->toBe('CV_Siti_Rahma.docx')
        ->and($chosen['extension'])->toBe('docx');
});

test('extractCvAttachment inspects document text when filenames are generic to choose CV over cover letter', function () {
    $buildDocxBytes = static function (string $text): string {
        $word = new PhpWord;
        $section = $word->addSection();
        foreach (explode("\n", $text) as $line) {
            $section->addText(trim($line));
        }
        $temp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'test_docx_'.uniqid('', true).'.docx';
        IOFactory::createWriter($word, 'Word2007')->save($temp);
        $bytes = (string) file_get_contents($temp);
        @unlink($temp);

        return $bytes;
    };

    $coverBytes = $buildDocxBytes(
        "Kepada Yth. HRD PT Danpac Pharma\nDengan hormat,\nSaya yang bertanda tangan di bawah ini bermaksud untuk melamar posisi Sales Executive.\nBesar harapan saya dapat bergabung. Atas perhatian Bapak/Ibu saya ucapkan terima kasih. Hormat saya, Andi."
    );
    $cvBytes = $buildDocxBytes(
        "Curriculum Vitae\nAndi Wijaya\nandi.wijaya@gmail.com | 081234567890\nPengalaman Kerja\nPT Sukses Makmur (2021 - Sekarang)\nPendidikan\nS1 Manajemen Universitas Indonesia\nKeahlian\nMicrosoft Excel, Negosiasi, CRM"
    );

    $att1 = Mockery::mock(Attachment::class);
    $att1->shouldReceive('getName')->andReturn('Dokumen_1.docx');
    $att1->shouldReceive('getExtension')->andReturn('docx');
    $att1->shouldReceive('getContent')->andReturn($coverBytes);

    $att2 = Mockery::mock(Attachment::class);
    $att2->shouldReceive('getName')->andReturn('Dokumen_2.docx');
    $att2->shouldReceive('getExtension')->andReturn('docx');
    $att2->shouldReceive('getContent')->andReturn($cvBytes);

    $message = Mockery::mock(Message::class);
    $message->shouldReceive('getAttachments')->andReturn(new AttachmentCollection([$att1, $att2]));

    $chosen = (new ImapIngestionService)->extractCvAttachment($message);

    expect($chosen)->not->toBeNull()
        ->and($chosen['original_name'])->toBe('Dokumen_2.docx');
});

test('extractCvAttachment prefers image-based Canva CV PDF over text cover letter attachment and falls back cleanly for single attachment', function () {
    $word = new PhpWord;
    $section = $word->addSection();
    $section->addText('Kepada Yth. HRD PT Danpac Pharma. Dengan hormat, saya yang bertanda tangan di bawah ini bermaksud untuk melamar pekerjaan. Hormat saya.');
    $temp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'test_cover_'.uniqid('', true).'.docx';
    IOFactory::createWriter($word, 'Word2007')->save($temp);
    $coverBytes = (string) file_get_contents($temp);
    @unlink($temp);

    $attCover = Mockery::mock(Attachment::class);
    $attCover->shouldReceive('getName')->andReturn('Dokumen_A.docx');
    $attCover->shouldReceive('getExtension')->andReturn('docx');
    $attCover->shouldReceive('getContent')->andReturn($coverBytes);

    $attImageCv = Mockery::mock(Attachment::class);
    $attImageCv->shouldReceive('getName')->andReturn('CV_Desain_Canva.pdf');
    $attImageCv->shouldReceive('getExtension')->andReturn('pdf');
    $attImageCv->shouldReceive('getContent')->andReturn('%PDF-1.4 image only');

    $multiMsg = Mockery::mock(Message::class);
    $multiMsg->shouldReceive('getAttachments')->andReturn(new AttachmentCollection([$attCover, $attImageCv]));

    $service = new ImapIngestionService;
    $chosenMulti = $service->extractCvAttachment($multiMsg);
    expect($chosenMulti['original_name'])->toBe('CV_Desain_Canva.pdf');

    // Fallback tunggal tetap memilih lampiran yang ada agar pelamar tidak tertolak
    $singleMsg = Mockery::mock(Message::class);
    $singleMsg->shouldReceive('getAttachments')->andReturn(new AttachmentCollection([$attCover]));
    $chosenSingle = $service->extractCvAttachment($singleMsg);
    expect($chosenSingle['original_name'])->toBe('Dokumen_A.docx');
});

test('resolveZipAttachment picks CV PDF inside multi-file ZIP instead of preceding cover letter or certificate', function () {
    $service = new ImapIngestionService;

    $zipPath = tempnam(sys_get_temp_dir(), 'multi_zip_');
    $zip = new ZipArchive;
    $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('01_Surat_Lamaran_Kerja.pdf', '%PDF-1.4 cover letter');
    $zip->addFromString('02_Ijazah_S1.pdf', '%PDF-1.4 ijazah');
    $zip->addFromString('03_CV_Andi_Pratama.pdf', '%PDF-1.4 real cv');
    $zip->close();

    $zipContent = file_get_contents($zipPath);
    @unlink($zipPath);

    $result = $service->resolveZipAttachment($zipContent);

    expect($result)->not->toBeNull()
        ->and($result['original_name'])->toBe('03_CV_Andi_Pratama.pdf')
        ->and($result['content'])->toBe('%PDF-1.4 real cv');
});
