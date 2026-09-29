<?php

namespace App\Providers;

use App\Models\Applications;
use App\Models\CandidateDocuments;
use App\Models\Candidates;
use App\Models\CandidateSkills;
use App\Observers\ApplicationsObserver;
use App\Observers\CandidateDocumentsObserver;
use App\Observers\CandidateSkillsObserver;
use App\Observers\CandidatesObserver;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Applications::observe(ApplicationsObserver::class);
        CandidateDocuments::observe(CandidateDocumentsObserver::class);
        Candidates::observe(CandidatesObserver::class);
        CandidateSkills::observe(CandidateSkillsObserver::class);
    }
}
