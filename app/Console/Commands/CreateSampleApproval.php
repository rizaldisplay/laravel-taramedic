<?php

namespace App\Console\Commands;

use App\Actions\Approval\SubmitApprovalRequest;
use App\Enums\Approval\JenisDokumen;
use App\Exceptions\ApprovalException;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Membuat pengajuan contoh agar Kotak Persetujuan bisa dicoba sebelum modul
 * sumber (PO, retur, dst.) tersedia. Ditolak di environment production.
 */
class CreateSampleApproval extends Command
{
    protected $signature = 'approvals:contoh {jenis : kode jenis dokumen, mis. purchase_order} {pengaju : username pengaju}';

    protected $description = 'Buat pengajuan contoh ke Pusat Persetujuan (bukan untuk production)';

    public function handle(SubmitApprovalRequest $submit): int
    {
        if (app()->environment('production')) {
            $this->error('Perintah ini tidak boleh dijalankan di production.');

            return self::FAILURE;
        }

        $jenis = JenisDokumen::tryFrom((string) $this->argument('jenis'));
        if ($jenis === null) {
            $this->error('Jenis dokumen tidak dikenal. Pilihan: '.implode(', ', array_column(JenisDokumen::cases(), 'value')));

            return self::FAILURE;
        }

        $user = User::query()->where('username', $this->argument('pengaju'))->first();
        if ($user === null) {
            $this->error('Pengguna tidak ditemukan.');

            return self::FAILURE;
        }

        try {
            $request = $submit->handle($jenis, $user, [
                'nomorDokumen' => 'CONTOH-'.now()->format('ymdHis'),
                'judul' => '[CONTOH] '.$jenis->label(),
                'ringkasan' => 'Pengajuan contoh untuk mencoba alur persetujuan. Tidak terkait dokumen nyata.',
                'unitPengaju' => $jenis->modul(),
            ]);
        } catch (ApprovalException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Pengajuan {$request->nomor} dibuat ({$request->steps()->count()} tahap).");

        return self::SUCCESS;
    }
}
