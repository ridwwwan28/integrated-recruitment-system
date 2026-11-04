<?php

namespace App\Console\Commands;

use App\Services\ImapIngestionService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:fetch-imap-applications {--limit=50 : Maksimal email yang diproses} {--all : Proses semua email, bukan hanya yang belum dibaca} {--dry-run : Uji coba parsing tanpa menyimpan data}')]
#[Description('Tarik email lamaran kerja dan berkas CV dari server IMAP')]
class FetchImapApplicationsCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(ImapIngestionService $service): int
    {
        $limit = (int) $this->option('limit');
        $onlyUnseen = ! $this->option('all');
        $dryRun = (bool) $this->option('dry-run');

        $this->info('Menghubungkan ke server IMAP ('.config('imap.accounts.default.host', 'localhost').')...');
        if ($dryRun) {
            $this->warn('Mode DRY-RUN aktif: data tidak akan disimpan ke database dan flag email tidak akan diubah.');
        }

        $result = $service->fetchAndIngest($limit, $onlyUnseen, $dryRun);

        $this->newLine();
        $this->table(
            ['Metrik', 'Jumlah'],
            [
                ['Total Email Diperiksa', $result['total_checked']],
                ['Lamaran Berhasil Dibuat', $result['created_count']],
                ['Dilewati (Skip / Duplikat / Tanpa CV)', $result['skipped_count']],
                ['Gagal (Error)', $result['failed_count']],
            ]
        );

        if ($result['failed_count'] > 0) {
            $this->error('Terdapat kesalahan saat proses penarikan email. Periksa log aplikasi untuk detailnya.');

            return self::FAILURE;
        }

        $this->info('Proses penarikan email selesai dengan sukses.');

        return self::SUCCESS;
    }
}
