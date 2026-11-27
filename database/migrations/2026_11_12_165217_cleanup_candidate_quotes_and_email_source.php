<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Jalankan migrasi: membersihkan tanda kutip pembungkus nama kandidat
     * dan mengubah status source lamaran hasil IMAP email dari Direct menjadi Email.
     */
    public function up(): void
    {
        // 1. Bersihkan tanda kutip pembungkus pada nama kandidat yang ada
        $candidates = DB::table('candidates')
            ->where('name', 'like', '"%')
            ->orWhere('name', 'like', "'%")
            ->orWhere('name', 'like', '%"%')
            ->orWhere('name', 'like', "%'")
            ->orWhere('name', 'like', '“%')
            ->orWhere('name', 'like', '%”')
            ->orWhere('name', 'like', '‘%')
            ->orWhere('name', 'like', '%’')
            ->get(['id', 'name']);

        foreach ($candidates as $candidate) {
            $cleaned = trim((string) preg_replace('/^[\s"\'“”‘’`]+|[\s"\'“”‘’`]+$/u', '', stripslashes($candidate->name)));
            if ($cleaned !== '' && $cleaned !== $candidate->name) {
                DB::table('candidates')->where('id', $candidate->id)->update(['name' => $cleaned]);
            }
        }

        // 2. Perbarui seluruh lamaran hasil tarikan email yang sebelumnya keliru berstatus 'Direct' menjadi 'Email'
        $emailAppIds = DB::table('email_ingestion_logs')
            ->whereNotNull('application_id')
            ->pluck('application_id')
            ->filter()
            ->unique()
            ->all();

        if (! empty($emailAppIds)) {
            DB::table('applications')
                ->where('source', 'Direct')
                ->whereIn('id', $emailAppIds)
                ->update(['source' => 'Email']);
        }
    }

    /**
     * Membalikkan migrasi (data yang sudah dibersihkan tidak perlu dikembalikan ke format kutip).
     */
    public function down(): void
    {
        // Operasi no-op yang aman
    }
};
