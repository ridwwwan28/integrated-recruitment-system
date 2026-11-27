<?php

namespace App\Console\Commands;

use App\Services\ImapIngestionService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:fetch-imap-applications {--account= : Akun IMAP spesifik (recruitment, ridwan, atau all)} {--folder= : Folder email spesifik, bisa beberapa dipisah koma (contoh: Applications,INBOX)} {--limit=50 : Maksimal email yang diproses per folder} {--all : Proses semua email, bukan hanya yang belum dibaca} {--dry-run : Uji coba parsing tanpa menyimpan data}')]
#[Description('Tarik email lamaran kerja dan berkas CV dari server IMAP')]
class FetchImapApplicationsCommand extends Command
{
    /**
     * Menjalankan perintah console.
     */
    public function handle(ImapIngestionService $service): int
    {
        @ini_set('memory_limit', '1024M');

        $limit = (int) $this->option('limit');
        $onlyUnseen = ! $this->option('all');
        $dryRun = (bool) $this->option('dry-run');
        $accountOpt = $this->option('account');
        $folderOpt = $this->option('folder');

        if ($dryRun) {
            $this->warn('Mode DRY-RUN aktif: data tidak akan disimpan ke database dan flag email tidak akan diubah.');
        }

        $defaultAccount = config('imap.default', 'recruitment');
        $selectedAccount = $accountOpt ?: $defaultAccount;

        $accountsToProcess = [];
        if ($selectedAccount === 'all') {
            $allAccounts = array_keys(config('imap.accounts', []));
            $accountsToProcess = array_values(array_filter($allAccounts, fn ($acc) => $acc !== 'default'));
        } else {
            $accountsToProcess = [$selectedAccount];
        }

        $aggregate = [
            'total_checked' => 0,
            'created_count' => 0,
            'skipped_count' => 0,
            'failed_count' => 0,
        ];

        foreach ($accountsToProcess as $account) {
            $folders = $folderOpt
                ? array_values(array_filter(array_map('trim', explode(',', $folderOpt))))
                : (config("imap.accounts.{$account}.folders") ?? [config("imap.accounts.{$account}.folder", 'INBOX')]);

            $folderLabel = is_array($folders) && count($folders) > 1
                ? '['.implode(', ', $folders).']'
                : "'".(is_array($folders) ? ($folders[0] ?? 'INBOX') : $folders)."'";

            $host = config("imap.accounts.{$account}.host", 'localhost');

            $this->info("Menghubungkan ke server IMAP ({$host}) akun '{$account}' folder {$folderLabel}...");

            $result = $service->fetchAndIngest($limit, $onlyUnseen, $dryRun, $account, $folders);

            $aggregate['total_checked'] += $result['total_checked'];
            $aggregate['created_count'] += $result['created_count'];
            $aggregate['skipped_count'] += $result['skipped_count'];
            $aggregate['failed_count'] += $result['failed_count'];
        }

        $this->newLine();
        $this->table(
            ['Metrik', 'Jumlah'],
            [
                ['Total Email Diperiksa', $aggregate['total_checked']],
                ['Lamaran Berhasil Dibuat', $aggregate['created_count']],
                ['Dilewati (Skip / Duplikat / Tanpa CV)', $aggregate['skipped_count']],
                ['Gagal (Error)', $aggregate['failed_count']],
            ]
        );

        if ($aggregate['failed_count'] > 0) {
            $this->error('Terdapat kesalahan saat proses penarikan email. Periksa log aplikasi untuk detailnya.');

            return self::FAILURE;
        }

        $this->info('Proses penarikan email selesai dengan sukses.');

        return self::SUCCESS;
    }
}
