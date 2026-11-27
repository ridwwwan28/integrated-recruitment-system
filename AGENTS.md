<laravel-boost-guidelines>
=== aturan dasar ===

# Laravel Boost Guidelines

Panduan Laravel Boost ini disusun khusus oleh tim pengembang Laravel untuk aplikasi ini. Ikuti panduan ini dengan saksama untuk memastikan praktik terbaik dalam pengembangan aplikasi Laravel.

## Konteks Dasar

Aplikasi ini adalah aplikasi Laravel yang berjalan di PHP 8.3. Anda adalah ahli dalam ekosistem Laravel. Selalu gunakan API yang sesuai dengan versi mayor terpasang dari setiap paket — jangan berasumsi mengenai versinya.

Sebelum menggunakan API suatu paket, pastikan versinya yang terpasang:
- Paket PHP: jalankan `composer show --direct` untuk melihat dependensi langsung beserta versinya, atau `composer show <vendor/package>` untuk satu paket tertentu.
- Paket JS: periksa `package.json` untuk melihat versi yang terpasang.

## Konvensi

- Anda wajib mematuhi seluruh konvensi kode yang ada pada aplikasi ini. Saat membuat atau menyunting berkas, periksa berkas di sekitarnya untuk melihat struktur, pendekatan, dan penamaan yang sesuai.
- Gunakan nama yang deskriptif untuk variabel dan metode. Contoh: `isRegisteredForDiscounts`, bukan `discount()`.
- Periksa komponen yang sudah ada untuk digunakan kembali sebelum membuat komponen baru.

## Skrip Verifikasi

- Jangan membuat skrip verifikasi mandiri atau menggunakan tinker jika pengujian otomatis sudah mencakup fungsi tersebut dan membuktikannya bekerja. Pengujian unit dan fitur lebih diutamakan.

## Struktur & Arsitektur Aplikasi

- Patuhi struktur direktori yang ada; jangan membuat folder dasar baru tanpa persetujuan.
- Jangan mengubah dependensi aplikasi tanpa persetujuan.

## Bundling Frontend

- Jika pengguna tidak melihat perubahan tampilan pada antarmuka, beri tahu mereka untuk menjalankan `npm run build`, `npm run dev`, atau `composer run dev`.

## Berkas Dokumentasi

- Anda hanya boleh membuat berkas dokumentasi jika diminta secara eksplisit oleh pengguna.

## Gaya Komunikasi

- Berikan penjelasan yang ringkas dan fokus pada hal penting daripada menjelaskan detail yang sudah jelas.

=== aturan boost ===

# Laravel Boost

## Aturan Proyek

- Proyek ini berisi aturan yang dikelompokkan per area pada `.ai/rules` jika direktori tersebut ada. Panduan framework dan paket yang hanya berlaku untuk path tertentu juga berada di sana di bawah `.ai/rules/boost`. Sebelum masuk ke mode rencana atau membuat/mengedit berkas, Anda WAJIB membuka `@.ai/rules/index.md`, membaca aturan yang relevan, dan menjalankan pencarian jika diperlukan. Jika `.ai/rules` belum ada, lanjutkan tanpa direktori tersebut.

## Artisan

- Jalankan perintah Artisan langsung melalui baris perintah (contoh: `php artisan route:list`). Gunakan `php artisan list` untuk melihat perintah yang tersedia dan `php artisan [command] --help` untuk memeriksa parameter.
- Periksa rute dengan `php artisan route:list`. Filter menggunakan: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Baca nilai konfigurasi menggunakan notasi titik: `php artisan config:show app.name`, `php artisan config:show database.default`. Atau baca langsung berkas konfigurasi dari folder `config/`.

## Tinker

- Jalankan kode PHP dalam konteks aplikasi untuk debugging. Jangan membuat data model baru tanpa persetujuan pengguna; lebih utamakan pengujian dengan factory. Utamakan perintah Artisan yang ada daripada kode kustom di tinker.
- Selalu gunakan tanda petik tunggal untuk mencegah ekspansi shell: `php artisan tinker --execute 'Your::code();'`
  - Gunakan petik ganda untuk string PHP di dalamnya: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Selalu gunakan kurung kurawal untuk struktur kendali (if, else, for, foreach), bahkan untuk satu baris pernyataan.
- Gunakan constructor property promotion PHP 8: `public function __construct(public GitHub $github) { }`. Jangan tinggalkan constructor kosong tanpa parameter kecuali bertipe private.
- Gunakan deklarasi return type yang eksplisit dan type hints untuk semua parameter metode: `function isAccessible(User $user, ?string $path = null): bool`
- Gunakan TitleCase untuk kunci Enum: `FavoritePerson`, `BestLake`, `Monthly`.
- Utamakan blok PHPDoc daripada komentar inline. Hanya tambahkan komentar inline untuk logika yang sangat kompleks.
- Gunakan definisi tipe array shape pada blok PHPDoc.

=== aturan deployment ===

# Deployment

- Laravel dapat di-deploy menggunakan Laravel Cloud atau hosting yang mendukung lingkungan PHP 8.3+.

=== aturan pengujian ===

# Penegakan Pengujian

- Setiap perubahan harus diuji secara terprogram. Tulis pengujian baru atau perbarui pengujian yang sudah ada, lalu jalankan untuk memastikan semua pengujian lulus.
- Jalankan pengujian seminimal mungkin yang diperlukan untuk menjaga kecepatan dan kualitas. Gunakan `php artisan test --compact` dengan nama berkas atau filter tertentu.

=== aturan inti laravel ===

# Praktik Standar Laravel

- Gunakan perintah `php artisan make:` untuk membuat berkas baru (migrasi, controller, model, dll.).
- Jika membuat kelas PHP umum, gunakan `php artisan make:class`.
- Berikan flag `--no-interaction` pada semua perintah Artisan agar berjalan tanpa meminta input pengguna.

### Pembuatan Model

- Saat membuat model baru, buat juga factory dan seeder yang bermanfaat. Tanyakan pengguna jika membutuhkan opsi lain dengan memeriksa `php artisan make:model --help`.

## API & Eloquent Resources

- Untuk API, utamakan penggunaan Eloquent API Resources dan versioning rute API kecuali rute yang ada belum menggunakannya.

## Pembuatan URL

- Saat membuat tautan ke halaman lain, utamakan rute bernama (named routes) dan fungsi helper `route()`.

## Pengujian

- Saat membuat model untuk pengujian, gunakan factory model tersebut. Periksa apakah factory memiliki state kustom sebelum mengatur model secara manual.
- Faker: Gunakan metode seperti `$this->faker->word()` atau `fake()->randomDigit()`. Ikuti konvensi yang sudah ada.
- Saat membuat test, gunakan `php artisan make:test [options] {name}` untuk membuat feature test, dan sertakan `--unit` untuk unit test. Sebagian besar test harus berupa feature test.

## Kendala Vite

- Jika muncul galat "Illuminate\Foundation\ViteException: Unable to locate file in Vite manifest", jalankan `npm run build` atau minta pengguna menjalankan `npm run dev` / `composer run dev`.

=== aturan pint ===

# Formatter Kode Laravel Pint

- Jika Anda mengubah berkas PHP, Anda wajib menjalankan `vendor/bin/pint --dirty --format agent` sebelum menyelesaikan perubahan untuk memastikan kode sesuai dengan gaya standar proyek.
- Jangan jalankan `vendor/bin/pint --test --format agent`, cukup jalankan `vendor/bin/pint --format agent` untuk memperbaiki gaya kode secara otomatis.

=== aturan pest ===

## Pest

- Proyek ini menggunakan Pest untuk pengujian. Buat pengujian: `php artisan make:test --pest {name}`.
- Argumen `{name}` tidak perlu menyertakan direktori test suite. Gunakan `php artisan make:test --pest SomeFeatureTest`, bukan `Feature/SomeFeatureTest`.
- Jalankan pengujian: `php artisan test --compact` atau dengan filter: `php artisan test --compact --filter=testName`.
- JANGAN menghapus test yang sudah ada tanpa persetujuan pengguna.

</laravel-boost-guidelines>

---

## Gambaran Umum Proyek

Integrated Recruitment System untuk Danpac. Laravel 13 + Filament v5 admin panel, database lokal MySQL + SQLite in-memory untuk pengujian, Tailwind CSS v4, PHP 8.3.

## Tech Stack (Terverifikasi)

| Lapisan | Versi | Catatan |
|---|---|---|
| PHP | 8.3.13 | ZTS VC19 x64 CLI |
| Laravel | 13.26.1 | Framework backend inti |
| Filament | 5.7.6 | Panel admin pada root path `/` |
| Tailwind CSS | 4.3.3 | Menggunakan plugin `@tailwindcss/vite`, bukan PostCSS |
| Vite | 8.2.1 | `laravel-vite-plugin` v3.2.0 |
| Basis Data | MySQL / SQLite | MySQL lokal (`integrated_recruitment_system`), SQLite in-memory untuk Pest |
| Pest | 4.7.8 | Test suite pengujian fitur & unit (`pest-plugin-laravel` v4.1.0) |
| Pint | 1.30.5 | Formatter kode (standar PSR-12 / Laravel) |

## Berkas Dokumentasi Utama

- `docs/TECH_STACK.md`: Dokumen acuan resmi arsitektur teknologi, paket terverifikasi, dan standar konvensi.
- `docs/PRD.md`: Product Requirement Document untuk sistem rekrutmen & skoring CV otomatis.
- `docs/TECH_SPEC.md`: Arsitektur teknis & pemetaan skema basis data untuk skoring CV & ingesti API.

## Perintah Utama

```bash
# Menjalankan server pengembangan (Vite, queue listener, dan server sekaligus)
composer run dev

# Kompilasi aset frontend
npm run build

# Menjalankan pengujian
php artisan test --compact
php artisan test --compact --filter=testName

# Format PHP setelah pengeditan (WAJIB)
vendor/bin/pint --dirty --format agent

# Membuat model baru beserta factory, migration, dan seeder
php artisan make:model ModelName -mfs --no-interaction

# Membuat test Pest baru
php artisan make:test --pest SomeFeatureTest --no-interaction

# Sinkronisasi data pengguna dari Mekari Talenta API
php artisan app:fetch-user-talenta

# Tarik email lamaran kerja melalui IMAP
php artisan app:fetch-imap-applications
```

## Konvensi Khusus Repositori

### Atribut Model (Gaya PHP 8)
Model menggunakan **PHP 8 attributes** untuk properti fillable/hidden — bukan array properti klasik `$fillable` / `$hidden`:
```php
#[Fillable(['name', 'email'])]
#[Hidden(['password', 'remember_token'])]
```

### Penamaan Model
Nama model berbentuk **Jamak (Plural)** (contoh: `Candidates`, `Departments`, `JobVacancies`, `JobCriterias`, `Applications`, `ApplicationScores`, `ApplicationScoreDetails`, `ApplicationHistories`, `Skills`, `CandidateSkills`). Hal ini berbeda dengan konvensi tunggal bawaan Laravel.

### Basis Data
- Koneksi pengembangan lokal: **MySQL** (`DB_CONNECTION=mysql`, database: `integrated_recruitment_system`)
- Koneksi pengujian: **SQLite In-Memory** (`:memory:` via `phpunit.xml`)
- Seluruh Foreign Key kustom wajib menyertakan `onDelete('cascade')`

### Skema Basis Data Rekrutmen & Mesin Skoring
- Lowongan & Kriteria: `job_vacancies`, `job_criterias`
- Master Skills & Keahlian Kandidat: `skills`, `candidate_skills`
- Lamaran & Skoring: `applications`, `application_scores`, `application_score_details`, `application_histories`

### Frontend
- Tailwind v4 dengan plugin `@tailwindcss/vite` (bukan berbasis PostCSS)
- Font: **Instrument Sans** via Bunny Fonts (dikonfigurasi pada `vite.config.js`)
- Tanpa framework JS tambahan (tanpa Vue, React, Livewire eksternal)
- Berkas entri JS: `resources/js/app.js`

### Panel Admin Filament
- Path panel: `/` (Root domain/path yang dikonfigurasi pada `AdminPanelProvider.php`)
- Tema: Tema kustom Tailwind via Vite (`resources/css/filament/admin/theme.css`)
- Logo brand: `public/img/danpac_logo.png` (tinggi: `3.75rem`)
- Warna primer: Blue, Font: Poppins

### Integrasi Eksternal
- `ApiRequestController` mengambil data karyawan dari **Mekari Talenta API** menggunakan autentikasi HMAC-SHA256
- Perintah Artisan `app:fetch-user-talenta` memicu sinkronisasi tersebut
- `ImapIngestionService` menarik email lamaran dari server IMAP Danpac Pharma

### Pengujian
- Menggunakan sintaks Pest v4 dengan closure `test()` dan asersi `expect()`
- Jalankan test dengan: `php artisan test --compact`

### Gaya Penulisan Kode
- Indentasi 4 spasi, LF line endings (`.editorconfig`)
- Berkas PHP wajib diformat menggunakan Pint setelah modifikasi: `vendor/bin/pint --dirty --format agent`
