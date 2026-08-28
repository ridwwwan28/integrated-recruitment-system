<?php

use App\Models\CandidateDocuments;
use App\Models\Candidates;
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
