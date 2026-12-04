# Dokumen Acuan Arsitektur & Tech Stack

Dokumen ini menjadi acuan utama mengenai susunan teknologi, versi dependensi terverifikasi, arsitektur basis data, layanan inti, penjadwalan tugas, serta konvensi kode yang digunakan dalam pengembangan aplikasi **Integrated Recruitment System**.

---

## 1. Ringkasan Versi Terverifikasi

| Komponen | Versi Terpasang | Keterangan |
| :--- | :--- | :--- |
| **PHP Runtime** | `8.3.13` (x64) | Mode CLI / ZTS Visual C++ 2019 |
| **Laravel Framework** | `13.26.1` | Framework backend utama (`composer.json`: `^13.17`) |
| **Filament Admin** | `5.7.6` | Panel admin pada root path (`/`) |
| **Tailwind CSS** | `4.3.3` | Menggunakan `@tailwindcss/vite` (tanpa PostCSS atau `tailwind.config.js`) |
| **Vite** | `8.2.1` | Asset bundler dengan `laravel-vite-plugin` `v3.2.0` |
| **Node.js & NPM** | `v20.19.5` / `11.10.1` | Runtime dan package manager frontend |
| **Database Development** | MySQL / MariaDB | Host `127.0.0.1:3306`, database `integrated_recruitment_system` |
| **Database Testing** | SQLite In-Memory | Dikonfigurasi pada `phpunit.xml` (`:memory:`, `QUEUE_CONNECTION=sync`) |
| **Testing Suite** | Pest `4.7.8` | Pest Laravel Plugin `4.1.0` dan Mockery `1.6.14` |
| **Code Formatter** | Laravel Pint `1.30.5` | Standar PSR-12 / Laravel Code Style |

---

## 2. Dependensi Composer (Backend)

### Dependensi Produksi (`require`)
- **`php`**: `^8.3`
- **`laravel/framework`**: `v13.26.1`
- **`filament/filament`**: `v5.7.6` (Full-stack admin panel dan komponen UI)
- **`laravel/sanctum`**: `v4.3.3` (Autentikasi token untuk REST API job portal ingestion)
- **`laravel/tinker`**: `v3.0.2` (REPL console)
- **`webklex/laravel-imap`**: `6.2.0` (Client IMAP untuk penarikan email lamaran)
- **`smalot/pdfparser`**: `v2.12.5` (Ekstraksi teks dari berkas PDF)
- **`phpoffice/phpword`**: `1.4.0` (Ekstraksi teks dari berkas DOC dan DOCX)

### Dependensi Pengembangan (`require-dev`)
- **`pestphp/pest`**: `v4.7.8` (Framework pengujian)
- **`pestphp/pest-plugin-laravel`**: `v4.1.0` (Integrasi Pest dengan Laravel)
- **`mockery/mockery`**: `1.6.14` (Mocking framework)
- **`laravel/pint`**: `v1.30.5` (Formatter kode PHP)
- **`laravel/boost`**: `v2.5.5` (Panduan pengembangan Laravel berbasis AI)
- **`laravel/pail`**: `v1.2.7` (Log viewer CLI secara langsung)
- **`laravel/pao`**: `v1.1.4` (Output pengujian yang diringkas untuk agent)
- **`nunomaduro/collision`**: `v8.9.5` (Penanganan galat CLI)
- **`fakerphp/faker`**: `v1.24.1` (Generator data palsu pada seeder dan factory)
- **`fruitcake/laravel-debugbar`**: `v4.4.5` (Toolbar debugging lokal)

---

## 3. Dependensi NPM (Frontend)

- **`vite`**: `8.2.1`
- **`tailwindcss`**: `4.3.3`
- **`@tailwindcss/vite`**: `4.3.3` (Integrasi resmi Vite untuk Tailwind v4)
- **`laravel-vite-plugin`**: `3.2.0` (Konektor Vite dengan Blade dan Laravel)
- **`fontaine`**: `0.8.0` (Kalkulasi metrik fallback font)
- **`concurrently`**: `10.0.5` (Menjalankan server web, queue listener, dan Vite bersamaan)
- **`@laravel/multiplex`**: `^0.4.1` (Optional dependency pada `package.json`)

### Konfigurasi Aset & Tipografi
- Berkas entri Vite (`vite.config.js`):
  - `resources/css/app.css`
  - `resources/js/app.js`
  - `resources/css/filament/admin/theme.css`
- Tanpa framework JavaScript tambahan (tanpa Vue, React, atau Livewire terpisah di luar bawaan Filament).
- Konfigurasi panel (`AdminPanelProvider.php`): path `/`, warna primer `Blue`, font UI Filament **Poppins**, logo `public/img/danpac_logo.png` (tinggi `3.75rem`), dan lebar konten penuh (`Width::Full`).
- Font tambahan: **Instrument Sans** via Bunny Fonts (bobot 400, 500, 600) pada `vite.config.js`.

---

## 4. Arsitektur Basis Data & Penyimpanan Berkas

- **Pengembangan Lokal**: MySQL dengan driver `mysql`.
- **Pengujian Otomatis**: SQLite in-memory (`:memory:`) dengan `QUEUE_CONNECTION=sync` melalui `phpunit.xml`.
- **Session, Cache, & Antrean**: Menggunakan tabel bawaan Laravel di database (`users`, `cache`, `jobs`, `personal_access_tokens`).
- **Skema Tabel Domain Rekrutmen**:
  - **Master Organisasi & Lowongan**: `departments`, `job_vacancies` (memiliki kolom `is_active` boolean dengan default `true`), `job_criterias`, dan `skills` (indeks unik pada `name`).
  - **Profil Kandidat**: `candidates`, `candidate_documents`, `candidate_educations`, `candidate_experiences`, dan `candidate_skills`.
  - **Lamaran & Penilaian**: `applications` (memiliki kolom `source` dan `job_vacant_id` nullable), `application_scores`, `application_score_details`, `application_histories`, dan `email_ingestion_logs` (mencatat `message_id`, `message_uid`, `account`, `folder`, `sender`, `subject`, `candidate_email`, `status`, `reason`, `application_id`).
- **Penyimpanan Berkas (Filesystem)**:
  - Menggunakan disk `local` dan `public`.
  - Berkas CV tersimpan pada direktori `cv/` dan `cvs/`.
  - Symlink aktif menghubungkan `storage/app/public` ke `public/storage`.

---

## 5. Arsitektur Layanan Inti & Integrasi

### A. Ekstraksi Dokumen CV & Multimodal AI (`CvParserService`)
- **Google Gemini API**: Default model `gemini-3.1-flash-lite` (`config/services.php`), dengan fallback berurutan ke `gemini-3.7-flash` dan `gemini-3.6-flash` untuk parsing teks CV (timeout 30 detik) maupun multimodal vision (PDF pindaian, gambar PNG/JPG/WEBP, atau ekspor Canva dengan lapisan teks di bawah 50 karakter).
- **OpenAI API**: Fallback model `gpt-4o-mini` (timeout 30 detik) apabila Gemini API gagal atau tidak tersedia.
- **Heuristic Parsing**: Fallback lokal berbasis pola regex untuk mengekstrak info pribadi, pendidikan, pengalaman kerja (menolak header bagian CV dan jabatan murni sebagai nama perusahaan), dan keahlian apabila seluruh panggilan AI gagal, tanpa mem-parsing ulang metadata kandidat bila teks PDF kosong.
- **Sanitasi & Normalisasi**:
  - `sanitizeUtf8()`: Membersihkan *surrogate pair* UTF-16 dan byte UTF-8 tidak valid agar aman disimpan ke MySQL/SQLite.
  - `sanitizeCandidateName()` & `isValidHumanCandidateName()`: Memformat nama ke **Title Case** (setiap awal kata huruf kapital), memisahkan teks CamelCase (misalnya `SandhikaHamzah` menjadi `Sandhika Hamzah`), mendukung nama 1 kata Indonesia di baris atas CV, memotong akhiran judul posisi pada nama berkas Jobstreet/SEEK (`extractNameFromCvFilename()`), menolak institusi pendidikan, nama kota, potongan kalimat bertitik, dan judul posisi, serta mempertahankan nama valid hasil ekstraksi email (`ImapIngestionService`) agar tidak tertimpa fallback heuristik yang tidak meyakinkan.
  - `sanitizeCandidateEmail()`: Memangkas spasi dan mengubah seluruh huruf email menjadi huruf kecil (*lowercase*), baik pada hasil AI (`decodeAiJson()`), heuristik (`parsePersonalInfo()`), maupun penyimpanan (`saveParsedDataToCandidate()`).

### B. Resolusi & Deduplikasi Kandidat (`CandidateResolutionService`)
- Menjadi titik tunggal pencarian kandidat (`findOrCreateCandidate()`) bagi ingesti IMAP dan REST API agar satu kandidat tidak dibuat ganda meskipun melamar ke beberapa lowongan berbeda.
- Urutan pencocokan sebelum membuat baris kandidat baru:
  1. Email pada tabel `candidates` (*case-insensitive* dan *trimmed*).
  2. Riwayat `candidate_email` atau `sender` pada `email_ingestion_logs` yang terhubung ke lamaran kandidat (mencegah duplikasi ketika email CV yang tersimpan berbeda dari email pengirim).
  3. Nomor telepon terstandarisasi minimal 9 digit (normalisasi awalan `62` ke `0`).
- **Auto-Merge (`mergeInto()`)**: Apabila saat menyimpan hasil parsing CV di `CvParserService::saveParsedDataToCandidate()` ditemukan bahwa email CV sudah dimiliki kandidat lain, seluruh relasi (`applications`, `candidate_documents` non-duplikat, `educations`, `experiences`, `skills`) digabungkan secara atomik ke profil yang sudah ada dan rekaman sementara dihapus.

### C. Scoring Engine Multi-Strategi (`ScoringEngineService`)
- Mengevaluasi kecocokan profil kandidat terhadap kriteria lowongan aktif dan menyimpan hasil ke `ApplicationScores` serta `ApplicationScoreDetails`.
- Menggunakan 5 strategi evaluasi terpisah:
  1. **Pendidikan**: Hierarki jenjang (`SMA/SMK` level 1 hingga `S3` level 5) disertai pencocokan rumpun jurusan dan sinonim (Bahasa Indonesia dan Inggris). Kandidat dengan jurusan yang tidak berkaitan dengan kriteria menerima 0 poin, sedangkan jenjang di bawah syarat tetap memperoleh poin parsial (50%) apabila bidang studinya berkaitan.
  2. **Pengalaman Kerja**: Menghitung durasi tahun nyata dari rentang `start_date` hingga `end_date` (termasuk `Present`/`sekarang`) dan `year_experience` keahlian, lalu memadankannya dengan posisi dan industri kriteria.
  3. **Domisili / Lokasi**: Mencocokkan `candidates.location` terhadap kota atau wilayah target (seperti cakupan Jabodetabek untuk Jakarta).
  4. **Keahlian Teknis & Multitools**: Tokenisasi kriteria multi-perangkat (seperti HTML5, CSS3, Javascript) dengan pemberian nilai proporsional berdasarkan jumlah komponen yang dikuasai.
  5. **Soft Skills & Kriteria Umum**: Evaluasi wajar berdasarkan kelengkapan profil dan kecocokan kata kunci profil.
- Setiap evaluasi ulang menghapus rincian kriteria usang (`whereNotIn`) yang tidak lagi menjadi bagian dari lowongan aktif lamaran tersebut.

### D. Penarikan Email Lamaran (`ImapIngestionService`)
- **Multi-Akun & Multi-Folder**: Mendukung akun `recruitment` (utama) dan `ridwan` (cadangan), dengan pemindaian folder berurutan (default `Applications,INBOX` pada akun `recruitment`) melalui `config/imap.php`.
- **Menjaga Status Unread**: Pengaturan `imap.options.mark_as_seen` bernilai default `false` (`IMAP_MARK_AS_SEEN=false`) agar email pada kotak masuk tidak otomatis ditandai terbaca setelah ditarik, dan idempotensi dijaga melalui `email_ingestion_logs` (`message_id` dan `message_uid`).
- **Penyaringan Email Non-Pelamar & Seleksi Lampiran CV Terbaik (`CvAttachmentSelectionService`)**: `detectNonApplicantReason()` menolak email internal `@danpacpharma.com`, email akun IMAP sistem sendiri, pengirim otomatis non-portal (`noreply@`, `mailer-daemon@`, dll.), balasan/terusan thread (`Re:`, `Fwd:` pada sumber `Email`), subjek/lampiran operasional HR (seragam, absensi, payroll, perubahan status, welcoming letter, spkwt, psikotest), serta undangan vendor/meeting. Seluruh email yang ditarik via IMAP wajib menyertakan lampiran dokumen valid (`PDF`, `DOC`, `DOCX`, atau `ZIP` berisi PDF/DOC/DOCX); email tanpa lampiran dokumen otomatis dilewati (`skipped`). Bila email membawa lebih dari satu lampiran atau arsip ZIP multi-berkas, `extractCvAttachment()` dan `resolveZipAttachment()` mendelegasikan evaluasi lintas format ke `CvAttachmentSelectionService` dengan menggabungkan skor nama berkas dan skor isi teks dokumen agar surat lamaran kerja, ijazah, maupun portofolio tidak mengalahkan berkas CV utama.
- **Pencocokan Lowongan Cerdas (`JobVacancyResolutionService`)**: `resolveJobVacancy()` pada `ImapIngestionService` serta endpoint API mendelegasikan pencocokan posisi ke `JobVacancyResolutionService` hanya terhadap `JobVacancies::active()`, dengan:
  1. **Dekode Subjek MIME & Pemisah Fleksibel**: Mendekode header subjek `=?...?=` (`decodeMimeSubject()`) dan mengenali pemisah `-` maupun `_` agar penamaan kota (`ME_BANDUNG`, `Marketing Executive _Jakarta`) atau nama kandidat (`Digital Marketing SPV_Novenda`) tetap terpisah akurat.
  2. **Tokenisasi, Singkatan, & Toleransi Typo**: Mengubah posisi ke level token inti, mengekspansi singkatan jabatan (`SPV` ke `supervisor`, `ME` ke `marketing executive`, `Socmed`, `Marcom`, `Comben`), mengabaikan kata penghubung (`and`, `&`, `dan`), mencegah false-positive substring pendek maupun kecocokan level generik (`staff`, `intern`) tanpa fungsi inti, serta mentoleransi salah ketik ringan via jarak Levenshtein (`<= 1` untuk token >= 5 huruf, `<= 2` untuk >= 7 huruf).
  3. **Validasi Kota Penempatan**: Jika kandidat dan lowongan sama-sama menyebut kota namun berbeda area, kecocokan ditolak (`0`); jika kandidat tidak menyebut kota sementara beberapa lowongan identik aktif di kota berbeda seri pada skor tertinggi, sistem menolak memilih acak (`0`).
- **Klasifikasi Sumber**: `source` terdiri dari `Email`, `Website` (pengajuan karir `danpac.co.id` dengan posisi valid), `Jobstreet`, `LinkedIn`, `Glints`, dan `Direct` (input manual admin Filament).

### E. REST API & Integrasi SDM Eksternal
- **Job Portal Ingestion API**: Endpoint `POST /api/v1/applications/ingest` (`routes/api.php`) yang dilindungi `auth:sanctum` (`JobPortalIngestionController`), menerima multipart file atau `cv_url` (termasuk arsip ZIP multi-berkas yang diseleksi melalui `CvAttachmentSelectionService`), memetakan `job_title` maupun `job_vacancy_id` hanya ke `JobVacancies::active()` melalui `JobVacancyResolutionService`, dan mengantrekan `ParseAndScoreCvJob`.
- **Mekari Talenta API**: Sinkronisasi data karyawan melalui `ApiRequestController` menggunakan autentikasi HMAC-SHA256 (`app:fetch-user-talenta`).

### F. Observers, Antrean, & Scheduler
- **Model Observers (`AppServiceProvider`)**: `ApplicationsObserver` (mencatat riwayat status/perpindahan lowongan serta menghitung ulang skor), `CandidateDocumentsObserver`, `CandidatesObserver`, dan `CandidateSkillsObserver`.
- **Job Antrean**: `ParseAndScoreCvJob` mengekstrak data CV, menyegarkan relasi aplikasi bila terjadi *auto-merge*, lalu menghitung skor kriteria.
- **Scheduler (`routes/console.php`)**:
  - `app:fetch-imap-applications`: berjalan tiap 5 menit (`everyFiveMinutes`), `withoutOverlapping()`, dan `runInBackground()`.
  - `app:fetch-user-talenta`: berjalan tiap 30 menit (`everyThirtyMinutes`) dan `withoutOverlapping()`.

---

## 6. Konvensi, Antislop, & Standar Kode Proyek

1. **Penamaan & Atribut Model Eloquent**:
   - Seluruh model menggunakan format **Plural** (contoh: `Candidates`, `Applications`, `JobVacancies`, `JobCriterias`, `Skills`, `CandidateSkills`).
   - Definisi properti menggunakan **PHP 8 Attributes** (`#[Fillable(['...'])]`, `#[Hidden(['...'])]`), bukan properti `$fillable` / `$hidden` klasik.
2. **Standar PHP & Integritas Basis Data**:
   - Seluruh metode menggunakan deklarasi return type dan parameter type hints eksplisit, kurung kurawal wajib pada seluruh struktur kendali, serta constructor property promotion PHP 8.
   - Seluruh Foreign Key kustom pada migrasi wajib menyertakan `onDelete('cascade')`.
3. **Antarmuka Filament & Lokalisasi Bahasa Indonesia**:
   - Halaman pengelolaan lowongan dan kriteria (`JobVacanciesResource`, `JobVacanciesForm`, `JobVacanciesTable`, `CriteriasRelationManager`) menggunakan Bahasa Indonesia penuh (label `Posisi`, `Departemen`, `Status` dengan badge hijau untuk `Aktif` dan merah untuk `Non-Aktif`, serta `Kriteria Penilaian` tanpa tombol `Kaitkan` dan `Pisahkan`).
   - Kartu statistik `Total Lowongan Aktif` (`DashboardStats`) dan tabel `Top 5 Kandidat Berdasarkan Skor CV` (`MyDashboard`) hanya menampilkan data dari lowongan yang berstatus aktif.
   - Komponen antarmuka mengikuti standar tata letak responsif, kontras terbaca, fokus keyboard yang jelas, serta menghindari elemen dekoratif tanpa fungsi.
4. **Standar Antislop (Kode & Teks)**:
   - **Higienitas Komentar (`antislop-code`)**: Menghindari komentar dekoratif (banner berulang, ALL CAPS, emoji, penomoran langkah kerja, atau komentar yang sekadar mengulang kode). Komentar teknis ditulis ringkas dalam Bahasa Indonesia untuk menjelaskan alasan atau batasan non-jelas.
   - **Higienitas Teks (`antislop-copywriting`)**: Menghindari karakter *em dash* (`U+2014`), istilah pemasaran generik, serta klaim tanpa bukti atau angka spekulatif pada teks antarmuka dan dokumentasi.
5. **Format Kode Wajib**:
   - Setiap perubahan berkas PHP wajib diformat dengan Laravel Pint sebelum finalisasi:
     ```bash
     vendor/bin/pint --dirty --format agent
     ```

---

## 7. Perintah Operasional Utama

```bash
# Menjalankan server pengembangan lengkap (Server, Queue Listener, Vite)
composer run dev

# Kompilasi aset frontend
npm run build

# Menjalankan pengujian (Pest)
php artisan test --compact
php -d memory_limit=1G artisan test --compact tests/Feature/CvParserServiceTest.php
php artisan test --compact --filter=NamaTest

# Format kode PHP dengan Pint
vendor/bin/pint --dirty --format agent

# Tarik email lamaran dari server IMAP
php artisan app:fetch-imap-applications
php artisan app:fetch-imap-applications --account=recruitment --folder=Applications,INBOX --dry-run

# Parse ulang CV kandidat dan hitung ulang skor lamaran
php artisan cv:reparse {candidate_id?}
php artisan cv:reparse --all --force-heuristic

# Sinkronisasi pengguna dari Mekari Talenta API
php artisan app:fetch-user-talenta

# Membuat personal access token API (Sanctum)
php artisan app:generate-token {email?}

# Memeriksa daftar jadwal tugas (Scheduler)
php artisan schedule:list
```
