<?php

namespace Database\Seeders;

use App\Models\ApplicationHistories;
use App\Models\Applications;
use App\Models\ApplicationScoreDetails;
use App\Models\ApplicationScores;
use App\Models\Candidates;
use App\Models\CandidateSkills;
use App\Models\Departments;
use App\Models\JobCriterias;
use App\Models\JobVacancies;
use App\Models\Skills;
use App\Models\User;
use Illuminate\Database\Seeder;

class RecruitmentSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Create a User if none exists or use a default one
        $user = User::first() ?? User::factory()->create([
            'name' => 'HR Admin',
            'email' => 'admin@danpac.com',
            'password' => bcrypt('password'),
        ]);

        // 2. Create Departments
        $techDept = Departments::factory()->create([
            'name' => 'Technology & Product',
            'description' => 'Software engineering, QA, and product management',
            'created_by' => $user->id,
        ]);

        $hrDept = Departments::factory()->create([
            'name' => 'Human Resources',
            'description' => 'Recruitment, employee relations, and training',
            'created_by' => $user->id,
        ]);

        // 3. Create Skills
        $skillsList = [
            'PHP', 'Laravel', 'Vue.js', 'React', 'Tailwind CSS',
            'MySQL', 'PostgreSQL', 'SQLite', 'Docker', 'Git',
            'REST API', 'JavaScript', 'TypeScript', 'Project Management',
        ];

        $skills = [];
        foreach ($skillsList as $skillName) {
            $skills[] = Skills::factory()->create([
                'name' => $skillName,
                'description' => "Penguasaan dalam teknologi {$skillName}",
            ]);
        }

        // 4. Create Job Vacancies
        $phpDevVacancy = JobVacancies::factory()->create([
            'title' => 'Senior PHP Developer',
            'department_id' => $techDept->id,
        ]);

        $productOwnerVacancy = JobVacancies::factory()->create([
            'title' => 'Product Owner',
            'department_id' => $techDept->id,
        ]);

        // 5. Create Job Criterias
        $criterias = [
            [
                'job_vacancy_id' => $phpDevVacancy->id,
                'criteria' => 'Pengalaman kerja PHP minimal 3 tahun',
                'point' => 40,
                'required' => true,
            ],
            [
                'job_vacancy_id' => $phpDevVacancy->id,
                'criteria' => 'Menguasai framework Laravel',
                'point' => 30,
                'required' => true,
            ],
            [
                'job_vacancy_id' => $phpDevVacancy->id,
                'criteria' => 'Menguasai relational database (MySQL/PostgreSQL)',
                'point' => 30,
                'required' => false,
            ],
            [
                'job_vacancy_id' => $productOwnerVacancy->id,
                'criteria' => 'Pengalaman sebagai Product Owner minimal 2 tahun',
                'point' => 50,
                'required' => true,
            ],
            [
                'job_vacancy_id' => $productOwnerVacancy->id,
                'criteria' => 'Kemampuan manajemen proyek dan komunikasi yang baik',
                'point' => 50,
                'required' => true,
            ],
        ];

        $dbCriterias = [];
        foreach ($criterias as $crit) {
            $dbCriterias[] = JobCriterias::factory()->create($crit);
        }

        // 6. Create Candidates
        $candidates = Candidates::factory(5)->create();

        // 7. Map Candidate Skills and Create Applications
        foreach ($candidates as $candidate) {
            // Assign 3-5 random skills
            $assignedSkills = collect($skills)->random(rand(3, 5));
            foreach ($assignedSkills as $skill) {
                CandidateSkills::factory()->create([
                    'candidate_id' => $candidate->id,
                    'skill_id' => $skill->id,
                    'year_experience' => rand(1, 8),
                ]);
            }

            // Apply to Senior PHP Developer
            $application = Applications::factory()->create([
                'candidate_id' => $candidate->id,
                'job_vacant_id' => $phpDevVacancy->id,
                'status' => 'applied',
            ]);

            // Create Application History
            ApplicationHistories::factory()->create([
                'application_id' => $application->id,
                'status' => 'applied',
                'notes' => 'Kandidat mengirimkan lamaran pertama kali.',
            ]);

            // Calculate scoring details (Mocked for Seeder)
            $score = ApplicationScores::factory()->create([
                'application_id' => $application->id,
                'total_scores' => 80,
                'max_scores' => 100,
                'percentage' => 80.00,
            ]);

            // Create score details for each criteria of the vacancy
            $vacancyCriterias = collect($dbCriterias)->where('job_vacancy_id', $phpDevVacancy->id);
            foreach ($vacancyCriterias as $crit) {
                ApplicationScoreDetails::factory()->create([
                    'application_score_id' => $score->id,
                    'criteria_id' => $crit->id,
                    'score' => rand(10, $crit->point),
                    'max_score' => $crit->point,
                ]);
            }
        }
    }
}
