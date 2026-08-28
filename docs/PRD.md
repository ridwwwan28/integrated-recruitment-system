# Product Requirement Document (PRD)
**Project Name**: Integrated Recruitment System - Automated CV Scoring
**Document Version**: 1.0
**Target Framework**: Laravel 13, Filament v5, SQLite, Tailwind CSS v4

---

## 1. Ringkasan Produk (Product Overview)
Integrated Recruitment System ini dirancang khusus untuk memfasilitasi dan mengotomatisasi proses rekrutmen di Danpac. Sistem ini bertindak sebagai pusat penerimaan lamaran dari berbagai saluran (upload manual oleh HR/Kandidat dan integrasi API dari Job Portal pihak ketiga). Nilai tambah utama dari sistem ini adalah **Scoring Engine otomatis**, yang membedah informasi dari CV dan mencocokkannya dengan kriteria pekerjaan (Job Criteria) menggunakan matriks penilaian yang dapat disesuaikan (customizable).

## 2. Tujuan & Sasaran (Objectives & Goals)
- **Efisiensi Waktu HR**: Mengurangi waktu seleksi awal (screening) secara drastis melalui sistem skoring otomatis.
- **Standarisasi Penilaian**: Menghilangkan bias dengan menerapkan bobot penilaian baku yang telah diatur berdasarkan kriteria spesifik tiap lowongan pekerjaan.
- **Penyatuan Saluran Lamaran**: Menjadikan sistem ini sebagai *Single Source of Truth* untuk lamaran, baik dari jalur mandiri maupun portal lowongan eksternal.

## 3. Pengguna (Target Audience / Personas)
1. **Recruiter / HR (Admin)**: Mengelola master data, membuat lowongan, menentukan kriteria penilaian, memantau hasil skor, dan mengelola tahapan (pipeline) rekrutmen melalui Filament Admin Panel.
2. **Kandidat (Candidate)**: Melakukan lamaran melalui sistem mandiri (jika ada) dan mengunggah CV.
3. **External Job Portal (System via API)**: Mengirimkan data kandidat beserta CV-nya secara programmatic ke dalam sistem untuk diproses.

## 4. Fitur Utama & Kebutuhan (Key Features & Requirements)

### 4.1. Manajemen Lowongan (Job Vacancy Management)
- Admin dapat membuat, mengubah, menutup, dan menghapus lowongan pekerjaan (`job_vacancies`).
- Setiap lowongan memiliki informasi deskripsi, lokasi, tipe pekerjaan, dan status aktif.

### 4.2. Manajemen Kriteria & Keterampilan (Criteria & Skills Configuration)
- **Master Skills**: Admin dapat memelihara database keterampilan (`skills`) yang relevan.
- **Job Criterias**: Admin dapat menentukan berbagai kriteria untuk setiap lowongan (`job_criterias`).
- *Tipe Kriteria*: Pendidikan, Pengalaman Kerja (Tahun), Penguasaan Skill (wajib/opsional), dll.
- *Bobot (Weighting)*: HR dapat memberikan bobot persentase atau poin pada setiap kriteria agar skoring lebih akurat.

### 4.3. Ingesti CV (CV Ingestion)
- **Manual Upload**: Endpoint atau antarmuka bagi HR/Kandidat untuk mengunggah file CV (PDF/DOCX).
- **API Job Portal**: Endpoint khusus (RESTful) yang menerima Payload dari Job Portal eksternal, berisi profil kandidat dan URL/file CV.

### 4.4. CV Parsing & Scoring Engine
Sistem akan memproses CV menggunakan parser (berbasis AI/regex/cloud service) untuk mengekstraksi text menjadi data terstruktur (Pendidikan, Pengalaman, Skill).
- Menyimpan hasil ekstraksi skill kandidat ke `candidate_skills`.
- **Scoring Engine**:
  - Mencocokkan data kandidat dengan `job_criterias`.
  - Menghitung nilai (`application_scores`) berdasarkan bobot tiap kriteria (`application_score_details`).
  - Menghasilkan **Total Skor** (contoh: 0 - 100) dan rekomendasi otomatis (contoh: *Highly Recommended, Recommended, Not Recommended*).

### 4.5. Candidate Tracking & History
- Menyimpan setiap lamaran pada `applications`.
- Melacak setiap perpindahan tahapan kandidat (Applied, Screened, Interview, Hired, Rejected) melalui `application_histories`.
- Filament Admin Panel akan menyajikan tabel daftar kandidat per lowongan, diurutkan (sortable) berdasarkan Total Skor tertinggi.

## 5. User Flow (Alur Sistem)

1. **Setup Kriteria (HR)**: HR membuat lowongan di Filament Panel -> HR menambahkan Kriteria (Pengalaman > 3 Tahun, Skill: PHP, Laravel).
2. **Penerimaan CV**:
   - *Flow A*: CV masuk dari API Portal Lowongan.
   - *Flow B*: Kandidat / HR upload CV secara manual.
3. **Ekstraksi & Skoring (System)**:
   - File CV dibaca oleh Parser.
   - Teks dikonversi menjadi data profil & skill kandidat.
   - Sistem membandingkan data dengan kriteria lowongan.
   - Skor final didapatkan dan disimpan ke database.
4. **Review (HR)**: HR membuka Filament Panel -> Mengakses Lowongan -> Melihat kandidat terurut berdasarkan skor -> Melanjutkan kandidat yang lolos ke tahap interview (memicu log di `application_histories`).

## 6. Logika Skoring (Scoring Logic) - High Level
Skor dihitung dari akumulasi *Sub-score* masing-masing kriteria.
Contoh:
- Kriteria 1: Pengalaman (Bobot 40%). Syarat: 3 Tahun. (Jika CV = 4 Tahun, Skor = 100 * 40% = 40).
- Kriteria 2: Skill PHP (Bobot 30%). Syarat: Mandatory. (Jika ada, Skor = 100 * 30% = 30).
- Kriteria 3: Pendidikan (Bobot 30%). Syarat: S1. (Jika S1, Skor = 100 * 30% = 30).
- **Total Skor**: 100.

Sistem membutuhkan *mapping* fleksibel di database agar HR dapat menyesuaikan aturan main ini kapan saja.

## 7. Metrik Sukses (Success Metrics)
- HR dapat melihat hasil skor CV kurang dari 1 menit setelah CV diunggah.
- API Job Portal dapat menerima payload tanpa error (99.9% Uptime SLA internal).
- Akurasi parsing CV memadai untuk mendukung pengambilan keputusan.

---
*Dokumen ini merupakan acuan utama pengembangan sistem. Segala perubahan struktur atau fitur besar harus di-update dalam dokumen ini.*
