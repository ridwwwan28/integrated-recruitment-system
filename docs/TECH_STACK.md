# Dokumen Acuan Arsitektur & Tech Stack

Dokumen ini merupakan acuan resmi (*single source of truth*) mengenai susunan teknologi, dependensi, arsitektur basis data, serta standar konvensi yang digunakan dalam pengembangan aplikasi **Integrated Recruitment System**.

---

## 1. Ringkasan Versi Terverifikasi

| Komponen | Versi Terpasang | Keterangan |
| :--- | :--- | :--- |
| **PHP Runtime** | `8.3.13` (x64) | Mode CLI / ZTS Visual C++ 2019 |
| **Laravel Framework** | `13.26.1` | Framework backend utama |
| **Filament Admin** | `5.7.6` | Panel admin pada root path (`/`) |
| **Tailwind CSS** | `4.3.3` | Menggunakan `@tailwindcss/vite` (tanpa PostCSS / `tailwind.config.js`) |
| **Vite** | `8.2.1` | Asset bundler dengan `laravel-vite-plugin` v3.2.0 |
| **Node.js & NPM** | `v20.19.5` / `11.10.1` | Runtime dan package manager frontend |
| **Database Development** | MySQL 8.x / MariaDB | Host `127.0.0.1:3306`, DB: `integrated_recruitment_system` |
| **Database Testing** | SQLite In-Memory | Dikonfigurasi pada `phpunit.xml` (`:memory:`) |
| **Testing Suite** | Pest `4.7.8` | Pest Laravel Plugin `4.1.0` & Mockery `1.6.14` |
| **Code Formatter** | Laravel Pint `1.30.5` | Standar PSR-12 / Laravel Code Style |

---

## 2. Dependensi Composer (Backend)

### Dependensi Produksi (`require`)
- **`php`**: `^8.3`
- **`laravel/framework`**: `v13.26.1`
- **`filament/filament`**: `v5.7.6` (Full-stack admin panel & UI framework)
- **`laravel/sanctum`**: `v4.3.3` (Autentikasi token untuk REST API job portal ingestion)
- **`laravel/tinker`**: `v3.0.2` (REPL console)
- **`webklex/laravel-imap`**: `6.2.0` (Client IMAP untuk penarikan email lamaran)
- **`smalot/pdfparser`**: `v2.12.5` (Ekstraksi teks murni dari berkas PDF)
- **`phpoffice/phpword`**: `1.4.0` (Ekstraksi teks dari berkas DOC dan DOCX)

### Dependensi Pengembangan (`require-dev`)
- **`pestphp/pest`**: `v4.7.8` (Framework pengujian)
- **`pestphp/pest-plugin-laravel`**: `v4.1.0` (Integrasi Pest dengan Laravel)
- **`mockery/mockery`**: `1.6.14` (Mocking framework)
- **`laravel/pint`**: `v1.30.5` (Pint code formatter)
- **`laravel/boost`**: `v2.5.5` (Alat panduan AI development)
- **`laravel/pail`**: `v1.2.7` (Real-time CLI log viewer)
- **`laravel/pao`**: `v1.1.4` (Output tester yang dioptimasi untuk AI agent)
- **`nunomaduro/collision`**: `v8.9.5` (Error handler CLI)
- **`fakerphp/faker`**: `v1.24.1` (Generator fake data pada seeder/factory)
- **`fruitcake/laravel-debugbar`**: `v4.4.5` (Toolbar debugging)

---

## 3. Dependensi NPM (Frontend)

- **`vite`**: `8.2.1`
- **`tailwindcss`**: `4.3.3`
- **`@tailwindcss/vite`**: `4.3.3` (Integrasi resmi Vite untuk Tailwind v4)
- **`laravel-vite-plugin`**: `3.2.0` (Konektor Vite dengan Blade/Laravel)
- **`fontaine`**: `0.8.0` (Font fallback metric calculation)
- **`concurrently`**: `10.0.5` (Menjalankan server web, queue listener, dan Vite secara simultan)

### Konfigurasi Aset & Tipografi
- Berkas entri Vite:
  - `resources/css/app.css`
  - `resources/js/app.js`
  - `resources/css/filament/admin/theme.css`
- Font UI Filament: **Poppins** (dikonfigurasi pada `AdminPanelProvider.php`).
- Font Tambahan: **Instrument Sans** via Bunny Fonts (bobot 400, 500, 600) pada `vite.config.js`.

---

## 4. Arsitektur Basis Data & Lingkungan

- **Pengembangan Lokal**: Menggunakan MySQL dengan driver `mysql`.
- **Pengujian Otomatis**: Menggunakan SQLite in-memory (`:memory:`) melalui konfigurasi `phpunit.xml`.
- **Session & Cache**: Driver `database` menggunakan tabel bawaan Laravel.
- **Penyimpanan Berkas (Filesystem)**:
  - Driver `local` dan `public`.
  - Berkas CV tersimpan di disk `local` dan `public` pada direktori `cv/` dan `cvs/`.
  - Storage symlink aktif dari `storage/app/public` menuju `public/storage`.

---

## 5. Layanan Eksternal, AI, & Integrasi

### A. Ekstraksi Dokumen CV & Multimodal AI
- **Google Gemini API**: Model `gemini-2.5-flash` / `gemini-1.5-flash` untuk parsing multimodal berkas CV visual (Canva, gambar, atau pindaian) serta penataan JSON skema profil.
- **OpenAI API**: Fallback LLM jika Gemini API tidak tersedia.
- **Heuristic Parsing**: Fallback lokal berbasis regex untuk mengekstrak informasi dasar (nama, nomor telepon, alamat, pengalaman, pendidikan) tanpa memerlukan koneksi AI eksternal.

### B. Scoring Engine Terbobot
- Sistem melakukan perbandingan dinamis antara kriteria lowongan (`job_criterias`) dan data profil kandidat.
- Skor akhir disimpan pada model `ApplicationScores` dan detail per kriteria pada `ApplicationScoreDetails`.

### C. Penarikan Email Lamaran (IMAP Ingestion)
- **Multi-Akun**: Mendukung akun `recruitment` (utama) dan `ridwan` (cadangan).
- **Multi-Folder**: Mendukung pemindaian berurutan (misal `Applications` lalu `INBOX`).
- **Klasifikasi Sumber (`source`)**:
  - `Email`: Seluruh email pelamar langsung yang ditarik via IMAP.
  - `Website`: Pengajuan dari formulir lowongan website Danpac.
  - `Jobstreet`, `LinkedIn`, `Glints`: Notifikasi dari portal pekerjaan terkait.
  - `Direct`: Eksklusif untuk lamaran yang diinput/diunggah manual oleh admin melalui form web Filament.

### D. Integrasi SDM (Mekari Talenta)
- Sinkronisasi data karyawan menggunakan autentikasi HMAC-SHA256 (`ApiRequestController`) melalui perintah konsol `app:fetch-user-talenta`.

---

## 6. Konvensi & Standar Kode Proyek

1. **Penamaan Model Eloquent**:
   - Seluruh model menggunakan format **Plural** (jamak), contoh: `Candidates`, `Applications`, `JobVacancies`, `JobCriterias`, `Skills`, `CandidateSkills`.
2. **Definisi Atribut Model**:
   - Menggunakan **PHP 8 Attributes** (`#[Fillable(['...'])]`, `#[Hidden(['...'])]`), bukan properti array `$fillable` klasik.
3. **Integritas Relasi Basis Data**:
   - Seluruh Foreign Key pada migrasi relasi kustom wajib menyertakan `onDelete('cascade')`.
4. **Higienitas Komentar Kode**:
   - Menghindari komentar dekoratif (banner ASCII, garis pembatas berlebihan, atau penomoran alur kerja langkah demi langkah).
   - Menuliskan komentar teknis dalam bahasa Indonesia yang ringkas dan menjelaskan *mengapa*, bukan sekadar menulis ulang apa yang sudah tampak dari kode.
5. **Format Kode**:
   - Setiap modifikasi berkas PHP wajib diformat menggunakan Laravel Pint sebelum finalisasi:
     ```bash
     vendor/bin/pint --dirty --format agent
     ```

---

## 7. Perintah Operasional Utama

```bash
# Menjalankan server pengembangan lengkap (Vite, Queue, Server)
composer run dev

# Kompilasi aset frontend
npm run build

# Menjalankan pengujian (Pest)
php artisan test --compact
php artisan test --compact --filter=NamaTest

# Format kode PHP dengan Pint
vendor/bin/pint --dirty --format agent

# Tarik email lamaran dari server IMAP
php artisan app:fetch-imap-applications
php artisan app:fetch-imap-applications --account=recruitment --folder=Applications,INBOX

# Sinkronisasi pengguna dari Mekari Talenta API
php artisan app:fetch-user-talenta
```
