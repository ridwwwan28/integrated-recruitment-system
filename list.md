# 📋 Spesifikasi & Action Plan: Ekstraksi CV ke Database & Koreksi Manual via UI Filament

Dokumen ini memuat arsitektur, pemetaan skema database, strategi parser, kebutuhan antarmuka pengguna (Filament Admin), serta checklist implementasi teknis agar data dari CV yang diunggah (pengalaman, pendidikan, keahlian, dan profil) dapat tersimpan ke tabel-tabel database dan dapat ditinjau serta diubah secara langsung dari UI Filament jika terdapat kekeliruan pembacaan.

---

## 1. Latar Belakang & Tujuan

### 1.1. Permasalahan
- Saat ini `CvParserService` baru melakukan ekstraksi kata kunci keahlian (*skills*) ke tabel `candidate_skills` dengan pencocokan regex sederhana.
- Data penting lainnya seperti **riwayat pendidikan (*education*)**, **pengalaman kerja (*experience*)**, **nomor telepon**, **usia**, dan **lokasi** belum diekstrak secara otomatis ke tabel relasional masing-masing.
- CV memiliki variasi tata letak (layout), bahasa (Indonesia/Inggris), serta format dokumen (PDF, DOCX) yang berpotensi menghasilkan *parsing error* atau data yang kurang akurat.
- Belum ada antarmuka di Filament UI untuk mengedit data pendidikan dan pengalaman kandidat secara terstruktur (hanya data diri dasar di `candidates`), sehingga HR tidak bisa mengoreksi kekeliruan hasil ekstraksi CV.

### 1.2. Tujuan
1. **Penyimpanan Terstruktur**: Semua entitas penting dari CV langsung masuk ke tabel relasional (`candidates`, `candidate_educations`, `candidate_experiences`, `candidate_skills`, `candidate_documents`).
2. **Koreksi Langsung via UI**: HR/Recruiter dapat melihat data hasil ekstraksi dan langsung mengoreksi/menambahkan data di form Filament jika ada informasi yang salah terbaca atau terlewat.
3. **Sinkronisasi Skoring Otomatis**: Setiap kali HR mengoreksi data (misal menambah skill atau mengubah durasi pengalaman), sistem dapat menghitung ulang skor kesesuaian (*recalculate score*) secara instan.

---

## 2. Pemetaan Data CV ke Skema Database

Struktur tabel di database telah tersedia melalui migration dan model Eloquent (model berformat jamak/plural). Berikut adalah pemetaan detail antara data CV dan kolom database target:

```
                      ┌────────────────────────┐
                      │       candidates       │
                      │  (Data Diri & Kontak)  │
                      └───────────┬────────────┘
                                  │ 1
        ┌─────────────────────────┼─────────────────────────┐
        │ 1..*                    │ 1..*                    │ 1..*
┌───────┴───────────────┐ ┌───────┴───────────────┐ ┌───────┴───────────────┐
│ candidate_experiences │ │ candidate_educations  │ │   candidate_skills    │
│  (Pengalaman Kerja)   │ │ (Riwayat Pendidikan)  │ │ (Keahlian & Pengalaman│
└───────────────────────┘ └───────────────────────┘ └───────────────────────┘
        │                         │                         │
        │ 1..*                    │                         │ 1..*
┌───────┴───────────────┐         │                 ┌───────┴───────────────┐
│  candidate_documents  │         │                 │        skills         │
│     (Berkas CV)       │         │                 │     (Master Data)     │
└───────────────────────┘         │                 └───────────────────────┘
                                  │ 1..*
                        ┌─────────┴───────────────┐
                        │      applications       │
                        │    (Lamaran & Skor)     │
                        └─────────────────────────┘
```

### 2.1. Tabel `candidates` (Informasi Diri Kandidat)
| Kolom | Tipe Data | Sumber dari CV | Deskripsi |
| :--- | :--- | :--- | :--- |
| `name` | `string` | Header / Baris Pertama CV | Nama lengkap kandidat |
| `email` | `string` | Regex Email | Alamat email aktif |
| `phone` | `string` | Regex Nomor Telepon | Nomor kontak / WhatsApp |
| `age` | `integer` | Regex Tanggal Lahir / Usia | Usia kandidat (estimasi dari tahun lahir atau tertulis langsung) |
| `location` | `text` | Bagian Alamat / Domisili | Kota atau alamat domisili kandidat |

### 2.2. Tabel `candidate_educations` (Riwayat Pendidikan)
Relasi: `candidate_id` -> `candidates.id` (`onDelete('cascade')`)
| Kolom | Tipe Data | Sumber dari CV | Deskripsi / Contoh |
| :--- | :--- | :--- | :--- |
| `degree` | `string` | Bagian Pendidikan | Jenjang pendidikan: `SMA/SMK`, `D3`, `S1 / Bachelor`, `S2 / Master`, `S3` |
| `major` | `string (nullable)` | Nama Jurusan / Program Studi | Contoh: `Teknik Informatika`, `Sistem Informasi`, `Manajemen` |
| `institution` | `string` | Nama Kampus / Sekolah | Contoh: `Universitas Indonesia`, `Institut Teknologi Bandung` |

### 2.3. Tabel `candidate_experiences` (Riwayat Pengalaman Kerja)
Relasi: `candidate_id` -> `candidates.id` (`onDelete('cascade')`)
| Kolom | Tipe Data | Sumber dari CV | Deskripsi / Contoh |
| :--- | :--- | :--- | :--- |
| `company` | `string (nullable)` | Nama Perusahaan Tempat Bekerja | Contoh: `PT Danpac Pharma`, `Tokopedia` |
| `position` | `string (nullable)` | Jabatan / Role | Contoh: `Backend Developer`, `HR Specialist` |
| `start_date` | `string (nullable)` | Periode Mulai | Contoh: `2021-01` atau `Jan 2021` |
| `end_date` | `string (nullable)` | Periode Selesai | Contoh: `2023-12` atau `Present` / `Sekarang` |

### 2.4. Tabel `candidate_skills` (Keahlian & Pengalaman)
Relasi: `candidate_id` -> `candidates.id`, `skill_id` -> `skills.id` (`onDelete('cascade')`)
| Kolom | Tipe Data | Sumber dari CV | Deskripsi / Contoh |
| :--- | :--- | :--- | :--- |
| `skill_id` | `foreignId` | Master Data `skills` | ID keahlian yang cocok dengan database master `skills` |
| `year_experience` | `integer (nullable)` | Bagian Durasi / Deskripsi | Lama pengalaman menguasai skill terkait dalam hitungan tahun |

### 2.5. Tabel `candidate_documents` (Berkas Fisik)
Relasi: `candidate_id` -> `candidates.id`
| Kolom | Tipe Data | Deskripsi |
| :--- | :--- | :--- |
| `type` | `string` | Tipe dokumen (`cv`, `portfolio`, `certificate`) |
| `filename` | `string` | Nama file asli yang diunggah |
| `file_path` | `string` | Path file tersimpan pada storage local / public |

---

## 3. Strategi & Desain CV Parser (`CvParserService`)

### 3.1. Alur Pemrosesan Berkas
```mermaid
flowchart TD
    A[Upload Berkas CV: PDF / DOCX / TXT] --> B[Simpan ke Storage disk local/cvs]
    B --> C[Ekstraksi Teks Mentah / Raw Text]
    C --> D{Pilih Metode Parser}
    D -->|Opsi 1: Regex & Pattern Heuristic| E[Ekstrak Header, Kontak, Section Regex]
    D -->|Opsi 2: AI / LLM JSON Extractor| F[Prompt Structured JSON ke AI API]
    E --> G[Standarisasi Schema Data JSON]
    F --> G
    G --> H[Penyimpanan Transaksional ke DB]
    H --> H1[Upsert Data Diri: candidates]
    H --> H2[Replace/Upsert: candidate_educations]
    H --> H3[Replace/Upsert: candidate_experiences]
    H --> H4[Match/Insert: candidate_skills]
    H --> I[Trigger Scoring Engine Otomatis]
```

### 3.2. Format JSON Standar Hasil Parser
Parser menghasilkan payload JSON terstandarisasi sebelum disimpan ke database:

```json
{
  "personal_info": {
    "name": "Budi Santoso",
    "email": "budi.santoso@example.com",
    "phone": "081234567890",
    "age": 27,
    "location": "Jakarta Selatan"
  },
  "educations": [
    {
      "degree": "S1",
      "major": "Teknik Informatika",
      "institution": "Universitas Bina Nusantara"
    }
  ],
  "experiences": [
    {
      "company": "PT Solusi Digital",
      "position": "Senior PHP Developer",
      "start_date": "2021-03",
      "end_date": "2024-01"
    },
    {
      "company": "CV Kreatif Mandiri",
      "position": "Junior Web Developer",
      "start_date": "2019-06",
      "end_date": "2021-02"
    }
  ],
  "skills": [
    {
      "name": "PHP",
      "year_experience": 5
    },
    {
      "name": "Laravel",
      "year_experience": 4
    },
    {
      "name": "MySQL",
      "year_experience": 4
    }
  ]
}
```

### 3.3. Logika Penyimpanan ke Database (Database Transaction)
Saat parsing selesai, sistem menjalankan proses `DB::transaction()`:
1. **Update Profile Kandidat**: Melengkapi `name`, `email`, `phone`, `age`, dan `location` jika sebelumnya masih kosong atau di-overwrite sesuai preferensi.
2. **Sinkronisasi Riwayat Pendidikan**: Menghapus data lama atau melakukan `updateOrCreate` pada tabel `candidate_educations`.
3. **Sinkronisasi Riwayat Pengalaman**: Menyimpan item pekerjaan ke `candidate_experiences`.
4. **Sinkronisasi Keahlian**:
   - Mengecek apakah nama keahlian sudah ada di tabel `skills`. Jika belum ada, sistem dapat secara otomatis menambahkannya (`Skills::firstOrCreate(['name' => $skillName])`).
   - Menyimpan relasi ke `candidate_skills` lengkap dengan estimasi tahun pengalaman.

---

## 4. Desain Antarmuka Pengguna (Filament Admin Panel)

Agar HR dapat melihat dan memperbaiki kekeliruan ekstraksi CV dengan mudah, antarmuka Filament diperbarui pada dua level: **Resource Kandidat (`CandidatesResource`)** dan **Resource Lamaran (`ApplicationsResource`)**.

### 4.1. Modifikasi Form Kandidat (`CandidatesForm.php`)
Menambahkan section relasi interaktif berbasis `Repeater` dan tab terorganisir:

1. **Tab / Section: Informasi Kandidat & Dokumen CV**
   - Field `name`, `email`, `phone`, `age`, `location`.
   - FileUpload `cv_file` (dengan fitur preview & download file).

2. **Section: Riwayat Pengalaman Kerja (`Repeater: experiences`)**
   - Menghubungkan form langsung ke relasi `experiences`.
   - Kolom form:
     - `company` (TextInput, placeholder: "Nama Perusahaan")
     - `position` (TextInput, placeholder: "Jabatan / Posisi")
     - `start_date` (TextInput / DatePicker, placeholder: "Bulan & Tahun Mulai")
     - `end_date` (TextInput / DatePicker, placeholder: "Bulan & Tahun Selesai / Present")
   - HR dapat menambah baris baru (*Add Experience*), mengedit teks yang salah dibaca dari CV, atau menghapus pengalaman yang tidak valid.

3. **Section: Riwayat Pendidikan (`Repeater: educations`)**
   - Menghubungkan form langsung ke relasi `educations`.
   - Kolom form:
     - `degree` (Select / TextInput: SMA/SMK, D3, S1, S2, S3)
     - `major` (TextInput, contoh: "Sistem Informasi")
     - `institution` (TextInput, contoh: "Universitas Gadjah Mada")

4. **Section: Keahlian & Keterampilan (`Repeater / Multiple Select: skills`)**
   - Menghubungkan form ke relasi `skills`.
   - Kolom form:
     - `skill_id` (Select dari tabel `skills`, searchable, createOptionForm jika ada skill baru)
     - `year_experience` (TextInput numeric: Lama pengalaman dalam tahun)

### 4.2. Action Cepat (Custom Actions) di UI Filament
1. **Action "Parse / Ekstrak Ulang CV" (`HeaderAction` di Halaman Edit):**
   - **Tujuan**: Jika berkas CV baru saja diganti, atau jika HR ingin mencoba membaca ulang dokumen yang ada.
   - **Aksi**: Menjalankan `CvParserService`, memperbarui data di form seketika, dan memunculkan notifikasi sukses beserta ringkasan item yang berhasil diekstrak.
2. **Action "Hitung Ulang Skor" (`Recalculate Score Action` di Applications):**
   - **Tujuan**: Saat HR selesai merevisi pengalaman, pendidikan, atau skill kandidat yang salah baca, HR cukup mengklik satu tombol untuk memperbarui skor kesesuaian lamaran.
   - **Aksi**: Menjalankan `ScoringEngineService::evaluateAndScore($application)` dan merefresh tabel / widget skor.

---

## 5. Checklist Implementasi (Action Items)

### Fase 1: Pembaruan Model & Relasi Eloquent
- [ ] Pastikan relasi di model `Candidates.php` lengkap:
  - `hasMany(CandidateEducations::class, 'candidate_id')`
  - `hasMany(CandidateExperiences::class, 'candidate_id')`
  - `hasMany(CandidateSkills::class, 'candidate_id')`
- [ ] Pastikan relasi inverse `belongsTo(Candidates::class, 'candidate_id')` terpasang di:
  - `CandidateEducations.php`
  - `CandidateExperiences.php`
  - `CandidateSkills.php`
- [ ] Pastikan atribut `#[Fillable(...)]` pada model `CandidateEducations` dan `CandidateExperiences` sudah mencakup seluruh field yang dibutuhkan.

### Fase 2: Peningkatan Service Ekstraksi (`CvParserService.php`)
- [ ] Tambahkan metode `parseAllCandidateData(Candidates $candidate, ?string $rawText = null): array` untuk mengekstrak data lengkap:
  - Kontak & Data Diri (Regex untuk email, phone, age, domisili).
  - Pendidikan (Regex matcher untuk jenjang D3/S1/S2 dan kata kunci universitas/sekolah).
  - Pengalaman Kerja (Regex matcher untuk tanggal/periode tahun, perusahaan, posisi).
  - Skills (Pencocokan kata kunci dari master `skills`).
- [ ] Buat metode transaksi penyimpanan data:
  - `saveParsedDataToCandidate(Candidates $candidate, array $parsedData): void`
- [ ] Sediakan opsi integrasi AI Parser (Gemini API / OpenAI API) sebagai parser presisi tinggi jika file dokumen memiliki tata letak kompleks.

### Fase 3: Pembaruan Antarmuka Filament (`CandidatesForm.php` & Resource)
- [ ] Tambahkan komponen `Repeater` untuk `experiences` di `CandidatesForm.php`:
  - `relationship('experiences')`
  - Form input: `company`, `position`, `start_date`, `end_date`.
- [ ] Tambahkan komponen `Repeater` untuk `educations` di `CandidatesForm.php`:
  - `relationship('educations')`
  - Form input: `degree`, `major`, `institution`.
- [ ] Tambahkan komponen `Repeater` untuk `skills` di `CandidatesForm.php`:
  - `relationship('skills')`
  - Form input: `skill_id`, `year_experience`.
- [ ] Tambahkan Action **"Parse Ulang CV"** di `EditCandidates.php` untuk menjalankan parser dan memuat ulang data ke form.

### Fase 4: Integrasi Halaman Lamaran (`ApplicationsForm.php` & Table)
- [ ] Tampilkan ringkasan kualifikasi kandidat (Pendidikan, Pengalaman, Skill) pada halaman view/edit lamaran.
- [ ] Tambahkan Action **"Hitung Ulang Skor (Recalculate Score)"** di baris tabel lamaran (`ApplicationsTable.php`) dan halaman edit (`EditApplications.php`).
- [ ] Hubungkan event update kandidat agar otomatis memicu kalkulasi ulang skor jika ada lamaran aktif terkait.

### Fase 5: Pengujian Otomatis (Automated Testing dengan Pest)
- [ ] Tulis test kasus parser di `tests/Feature/CvParserServiceTest.php`:
  - Menguji keberhasilan ekstraksi nama, kontak, pendidikan, pengalaman, dan skill dari file dummy.
- [ ] Tulis test kasus penyimpanan relasi di database:
  - Memverifikasi record di `candidate_educations` dan `candidate_experiences` terbuat dengan benar.
- [ ] Tulis test kasus koreksi data via UI Filament:
  - Memverifikasi data yang diedit melalui form tersimpan ke database dan memicu perubahan nilai di `application_scores`.
- [ ] Jalankan formatter kode: `vendor/bin/pint --dirty --format agent`.

---

## 6. Contoh Alur Penanganan Kasus (Use Case Scenarios)

### Skenario A: Parsing Sukses Normal
1. HR membuat lamaran baru dan mengunggah berkas `cv_john_doe.pdf`.
2. `ParseAndScoreCvJob` berjalan di background.
3. Teks diekstrak -> Sistem menyimpan 2 riwayat pendidikan, 3 pengalaman kerja, dan 5 skill ke tabel database terkait.
4. Skor kesesuaian lamaran dihitung dan muncul di dashboard (misal: 85%).

### Skenario B: Terjadi Salah Baca pada CV (Koreksi Manual via UI)
1. Pada CV tertulis *"Frontend Dev 3 Tahun"*, namun parser salah menginterpretasikan menjadi *"1 Tahun"*.
2. HR membuka menu **Kandidat** -> Pilih kandidat -> Klik **Edit**.
3. Di bagian **Keahlian & Pengalaman**, HR melihat baris skill *"Frontend"* dengan durasi `1`.
4. HR mengubah angka `1` menjadi `3`, lalu klik **Simpan (Save Changes)**.
5. HR membuka menu **Lamaran** -> Klik tombol **"Hitung Ulang Skor"** -> Skor pelamar langsung terupdate sesuai bobot pengalaman yang baru.

### Skenario C: CV Berupa Gambar / Non-Selectable PDF
1. Jika file PDF adalah hasil scan (tidak ada teks yang dapat diekstrak oleh parser lokal), sistem menampilkan notifikasi peringatan: *"Teks CV tidak dapat dibaca secara otomatis. Silakan lengkapi data kualifikasi kandidat secara manual."*
2. Form tetap terbuka sehingga HR dapat mengetikkan pendidikan, pengalaman, dan keahlian secara langsung pada form tanpa terhalang kegagalan parsing.

---

*Dokumen ini menjadi acuan spesifikasi dan panduan pengerjaan teknis untuk modul CV Parser & Manajemen Kualifikasi Kandidat.*
