# Technical Specification & Database Architecture
**Project Name**: Integrated Recruitment System - Automated CV Scoring
**Document Version**: 1.0
**Tech Stack**: Laravel 13, PHP 8.3, Filament v5, SQLite

---

## 1. Arsitektur Sistem (System Architecture)
- **Framework Core**: Laravel 13 berjalan di PHP 8.3.
- **Admin Panel**: Filament v5 (Akses melalui path `/admin`).
- **Database**: SQLite (default connection `DB_CONNECTION=sqlite`). Seluruh Foreign Keys menggunakan `onDelete('cascade')`.
- **API Security**: 
  - Endpoint Job Portal diproteksi dengan Bearer Token (Laravel Sanctum) atau skema Auth yang telah disepakati.
  - *Catatan:* Sinkronisasi pegawai internal (Talenta) berjalan terpisah menggunakan HMAC-SHA256 Auth.
- **Standar Kode (Code Convention)**:
  - Model menggunakan bentuk **Plural** (Contoh: `JobVacancies`, `Applications`).
  - Properti model dikonfigurasi menggunakan **PHP 8 Attributes** (contoh: `#[Fillable([...])]`), bukan array `$fillable`.

## 2. Struktur Database (Database Schema)

Sistem skoring bergantung pada relasi antara entitas lowongan, kriteria, master skill, dan histori pelamar.

### 2.1. Master Data & Kriteria
- **`job_vacancies`**
  - `id` (Primary Key)
  - `title` (string)
  - `description` (text)
  - `is_active` (boolean, default: true)
  - `timestamps`

- **`job_criterias`**
  - `id` (Primary Key)
  - `job_vacancies_id` (Foreign Key -> `job_vacancies.id`)
  - `name` (string) - *Contoh: "Pengalaman Kerja", "Pendidikan Terakhir", "Penguasaan PHP"*
  - `type` (string) - *Enum: 'experience_years', 'education_level', 'mandatory_skill'*
  - `weight` (integer) - *Persentase bobot (1-100)*
  - `required_value` (string) - *Target nilai (Contoh: "3" untuk tahun, "S1" untuk pendidikan)*
  - `timestamps`

- **`skills`**
  - `id` (Primary Key)
  - `name` (string, unique) - *Contoh: "Laravel", "MySQL"*

### 2.2. Lamaran & CV (Applications)
- **`applications`**
  - `id` (Primary Key)
  - `job_vacancies_id` (Foreign Key -> `job_vacancies.id`)
  - `candidate_name` (string)
  - `candidate_email` (string)
  - `cv_path` (string) - *Path storage file CV PDF/DOCX*
  - `status` (string) - *Enum: 'applied', 'screened', 'interview', 'hired', 'rejected'*
  - `timestamps`

- **`candidate_skills`** (Hasil dari CV Parsing)
  - `id` (Primary Key)
  - `applications_id` (Foreign Key -> `applications.id`)
  - `skills_id` (Foreign Key -> `skills.id`)

### 2.3. Skoring (Scoring Engine)
- **`application_scores`**
  - `id` (Primary Key)
  - `applications_id` (Foreign Key -> `applications.id`)
  - `total_score` (decimal/float) - *Skor 0-100*
  - `recommendation` (string) - *'Highly Recommended', 'Recommended', 'Not Recommended'*
  - `timestamps`

- **`application_score_details`**
  - `id` (Primary Key)
  - `application_scores_id` (Foreign Key -> `application_scores.id`)
  - `job_criterias_id` (Foreign Key -> `job_criterias.id`)
  - `score_obtained` (decimal/float) - *Nilai parsial yang didapat untuk kriteria ini*

- **`application_histories`**
  - `id` (Primary Key)
  - `applications_id` (Foreign Key -> `applications.id`)
  - `status` (string) - *Status pada saat history dicatat*
  - `notes` (text, nullable)
  - `timestamps`

## 3. Integrasi API (Job Portal Ingestion)
Endpoint untuk menerima kandidat dari Job Portal eksternal.

- **Endpoint**: `POST /api/v1/applications/ingest`
- **Request Payload (JSON)**:
  ```json
  {
    "job_vacancy_id": 12,
    "candidate_name": "Budi Santoso",
    "candidate_email": "budi.s@example.com",
    "cv_url": "https://jobportal.com/cv/download/abcde12345.pdf",
    "skills": ["PHP", "Laravel", "REST API"] // Opsional, bisa dilempar langsung atau diekstrak di sisi kita
  }
  ```
- **Proses (Background Job disarankan)**:
  1. Validasi API Token & data payload.
  2. Download CV dari `cv_url` dan simpan ke Storage lokal.
  3. Buat record di `applications`.
  4. Trigger Event/Job `ParseAndScoreCvJob`.

## 4. Arsitektur Kode (Code Architecture)

- **`App\Services\CvParserService`**: 
  Bertanggung jawab membaca file CV (PDF/DOCX), menggunakan *regex* atau integrasi pihak ke-3 (contoh: OpenAI API / Textract) untuk mengambil teks dan memetakannya ke `candidate_skills`, tahun pengalaman, serta tingkat pendidikan.

- **`App\Services\ScoringEngineService`**:
  Berisi *business logic* kalkulasi. 
  - Loop melalui semua `job_criterias` yang terhubung ke `job_vacancy`.
  - Bandingkan profil kandidat yang telah diekstrak dengan `required_value` di kriteria.
  - Hitung bobot, simpan ke `application_score_details`, lalu akumulasikan ke `application_scores.total_score`.

- **Event/Observer**:
  - `ApplicationsObserver::created()`: Akan memicu job asinkron agar UI/API response tidak memblokir proses parsing yang berpotensi memakan waktu lama.
  - `ApplicationsObserver::updated()`: Apabila kolom `status` berubah, sistem secara otomatis *insert* record baru ke tabel `application_histories`.

## 5. Deployment & Testing
- Menggunakan **Pest v4** (`php artisan test --compact`) untuk pengujian Fitur & Unit Test, difokuskan pada:
  - Test keakuratan kalkulasi di `ScoringEngineService`.
  - Feature test untuk Ingest API endpoint.
- File PHP wajib di-*format* menggunakan **Laravel Pint** (`vendor/bin/pint --dirty --format agent`) sebelum *commit*.
