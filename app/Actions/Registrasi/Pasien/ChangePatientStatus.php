<?php

namespace App\Actions\Registrasi\Pasien;

use App\Enums\Patient\AlasanNonaktif;
use App\Enums\Visit\VisitStatus;
use App\Models\Patient;
use App\Services\AuditLogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Aktifkan / nonaktifkan pasien. Master pasien tidak pernah dihapus: rekam medis
 * wajib disimpan (Permenkes 24/2022). Pasien nonaktif tidak bisa didaftarkan berobat.
 */
final class ChangePatientStatus
{
    public function execute(Patient $patient, bool $aktif, ?AlasanNonaktif $alasan, ?string $catatan, ?int $userId): Patient
    {
        if ($patient->is_active === $aktif) {
            throw ValidationException::withMessages([
                'aktif' => $aktif ? 'Pasien sudah aktif.' : 'Pasien sudah nonaktif.',
            ]);
        }
        if (! $aktif && $patient->visits()->whereIn('status', $this->openStatuses())->exists()) {
            throw ValidationException::withMessages([
                'aktif' => 'Pasien masih memiliki kunjungan yang berjalan. Selesaikan kunjungan terlebih dahulu.',
            ]);
        }

        DB::transaction(function () use ($patient, $aktif, $alasan, $catatan, $userId) {
            $patient->forceFill($aktif ? [
                'is_active' => true,
                'alasan_nonaktif' => null,
                'catatan_nonaktif' => null,
                'nonaktif_at' => null,
                'nonaktif_by' => null,
                'updated_by' => $userId,
            ] : [
                'is_active' => false,
                'alasan_nonaktif' => $alasan?->value,
                'catatan_nonaktif' => $catatan,
                'nonaktif_at' => now(),
                'nonaktif_by' => $userId,
                'updated_by' => $userId,
            ])->save();
        });

        AuditLogService::record($userId, $aktif ? 'patient.activate' : 'patient.deactivate',
            $aktif ? 'Pasien diaktifkan kembali' : 'Pasien dinonaktifkan', null, [
                'patient_id' => $patient->id,
                'alasan' => $alasan?->value,
            ], $patient);

        return $patient->refresh();
    }

    /** @return list<string> */
    private function openStatuses(): array
    {
        return array_map(fn (VisitStatus $s) => $s->value, [
            VisitStatus::Terdaftar, VisitStatus::Dipanggil, VisitStatus::Dilewati, VisitStatus::Dilayani,
        ]);
    }
}
