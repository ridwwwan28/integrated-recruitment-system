# Laporan QA & Bug Review
*Terakhir Diperbarui: 28 Agustus 2026*

Sebagai bagian dari proses Quality Assurance, pengujian (Pest) fungsionalitas berjalan sukses dan standar penulisan kode (Pint) telah terpenuhi. Namun, dari segi arsitektur kode dan *best-practice*, ada beberapa **Bug Logika, Potensi Masalah Performa, dan Isu Fitur** yang kritis dan perlu diperbaiki. 

Berikut adalah **Daftar Temuan (Bug & Error)** untuk segera ditangani oleh tim pengembang:

### 🔴 1. Critical Bug: Ekstraksi Teks dari PDF/DOCX (Logical Error)
- **Lokasi File**: `app/Services/CvParserService.php`
- **Masalah**: Service ini mencoba membaca file PDF dan DOCX layaknya file teks biasa menggunakan `Storage::get($cvDoc->file_path)`. Karena PDF/DOCX adalah file binary, regex `preg_match()` tidak akan bisa membaca/mencari *skill* yang ada di dalam dokumen. 
- **Solusi (Action Item)**: Integrasikan library ekstraksi teks, contohnya menggunakan package `spatie/pdf-to-text` untuk PDF, atau `phpoffice/phpword` untuk dokumen DOCX agar file diubah menjadi *plain-text* murni sebelum dicocokkan menggunakan regex.

### 🔴 2. High Bug: Race Condition & Double Dispatch pada Job Parsing CV
- **Lokasi File**: `app/Observers/ApplicationsObserver.php` dan `app/Filament/Resources/Applications/Pages/CreateApplications.php`
- **Masalah**: Ketika HR membuat lamaran *(Application)* baru lengkap beserta unggahan CV-nya, `ApplicationsObserver` akan langsung men-dispatch `ParseAndScoreCvJob`. Sesaat setelahnya, fungsi `afterCreate` di Filament *juga* men-dispatch Job yang sama setelah menyimpan `CandidateDocuments`.
- **Dampak**: Job akan dieksekusi 2 kali secara hampir bersamaan. Karena Job pertama dijalankan oleh Observer *sebelum* `CandidateDocuments` selesai di-_insert_ oleh Filament controller, parser akan gagal menemukan file CV-nya dan mungkin men-skoring berdasarkan profil default.
- **Solusi (Action Item)**: Hapus dispatch Job di observer `ApplicationsObserver::created` (jika sistem menjamin Job akan dipanggil via controller), **ATAU** atur *flag/state* agar Job hanya dipanggil saat dipastikan file fisik dokumen telah sepenuhnya tersimpan di *database*.

### 🟡 3. Medium Issue: N+1 Query Problem di Filament Tables (Performance)
- **Lokasi File**: `ApplicationsTable.php` dan `CandidatesTable.php`
- **Masalah**: Pada *table actions* dan deklarasi kolom, terdapat pemanggilan relasi database di dalam _closure_: `$record->candidate?->documents()->whereIn('type', ['cv', 'CV'])->exists()`. Kode ini dipanggil untuk **setiap baris** di dalam tabel, yang menyebabkan ratusan kueri SQL *(N+1 Problem)* bila data kandidat banyak.
- **Solusi (Action Item)**: Modifikasi `ApplicationsResource::table()` dan `CandidatesResource::table()` menggunakan fungsi modifikasi kueri bawaan Filament, contoh:
  `$table->modifyQueryUsing(fn (Builder $query) => $query->with('candidate.documents'))`.

### 🟡 4. Medium Bug: Konfigurasi Storage Disk yang Meleset (Inconsistency)
- **Lokasi File**: `CandidatesForm.php` vs `CvParserService.php`
- **Masalah**: Komponen `FileUpload::make('cv_file')` di Filament secara *default* akan menyimpan file menggunakan disk `public` (`storage/app/public/`). Namun di `CvParserService`, fungsi yang dipakai adalah `Storage::exists()` tanpa mendefinisikan disk, sehingga ia menggunakan disk `local` bawaan Laravel (`storage/app/private/`).
- **Dampak**: Apabila suatu saat konfigurasi filesystem default Laravel diubah, parser *tidak akan bisa menemukan CV* karena beda root folder direktori. 
- **Solusi (Action Item)**: Tambahkan parameter secara spesifik pada komponen FileUpload Filament: `->disk('local')`.

### ⚪ 5. Low Issue: Penumpukan / Orphan File (Memory Leakage)
- **Lokasi File**: Di level Data Models (`CandidateDocuments` atau Observers)
- **Masalah**: Ketika admin menggunakan fungsi `DeleteAction` di Filament untuk menghapus Kandidat, Lamaran, atau Dokumen secara permanen, baris data di database memang terhapus, tetapi **file fisik CV** (`.pdf` / `.docx`) yang ada di folder `storage/app/cvs/` tidak ikut terhapus.
- **Solusi (Action Item)**: Buat `CandidateDocumentsObserver` (metode `deleted`) atau gunakan event `deleting` pada Model untuk secara otomatis menjalankan perintah `Storage::delete($document->file_path);` saat data tersebut dihapus dari sistem.
