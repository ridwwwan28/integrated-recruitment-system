<?php

namespace App\Observers;

use App\Models\ApplicationHistories;
use App\Models\Applications;
use App\Models\JobVacancies;
use App\Services\ScoringEngineService;

class ApplicationsObserver
{
    /**
     * Handle the Applications "created" event.
     */
    public function created(Applications $application): void
    {
        // 1. Log initial application history
        ApplicationHistories::create([
            'application_id' => $application->id,
            'status' => $application->status ?? 'applied',
            'notes' => 'Lamaran baru berhasil diterima sistem.',
        ]);

    }

    /**
     * Handle the Applications "updated" event.
     */
    public function updated(Applications $application): void
    {
        if ($application->wasChanged('status')) {
            ApplicationHistories::create([
                'application_id' => $application->id,
                'status' => $application->status,
                'notes' => 'Status lamaran diperbarui menjadi '.ucfirst($application->status),
            ]);
        }

        if ($application->wasChanged('job_vacant_id')) {
            $oldVacancyId = $application->getRawOriginal('job_vacant_id');
            $oldVacancy = $oldVacancyId ? JobVacancies::find($oldVacancyId) : null;
            $newVacancy = $application->vacancy;

            $oldTitle = $oldVacancy?->title ?? 'Tidak Ada Lowongan';
            $newTitle = $newVacancy?->title ?? 'Tidak Ada Lowongan';

            ApplicationHistories::create([
                'application_id' => $application->id,
                'status' => $application->status,
                'notes' => "Lowongan pekerjaan diubah dari {$oldTitle} menjadi {$newTitle}.",
            ]);

            app(ScoringEngineService::class)->evaluateAndScore($application);
        }
    }
}
