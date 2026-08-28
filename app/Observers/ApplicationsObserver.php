<?php

namespace App\Observers;

use App\Models\ApplicationHistories;
use App\Models\Applications;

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
        if ($application->isDirty('status')) {
            ApplicationHistories::create([
                'application_id' => $application->id,
                'status' => $application->status,
                'notes' => 'Status lamaran diperbarui menjadi '.ucfirst($application->status),
            ]);
        }
    }
}
