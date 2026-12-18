<?php

namespace App\Actions\Registrasi\Pasien;

use App\DTOs\Registrasi\PatientData;
use App\Events\PatientUpdated;
use App\Models\Patient;

final class UpdatePatient
{
    /**
     * Nomor RM, nomor IHS, dan status SATUSEHAT tidak pernah diubah dari sini.
     *
     * @param  array<string, string>  $regionNames
     */
    public function execute(Patient $patient, PatientData $data, array $regionNames, ?int $updatedBy = null): Patient
    {
        $patient->fill([
            ...$data->toAttributes(),
            ...$regionNames,
            'updated_by' => $updatedBy,
        ]);

        // Nomor identitas berubah -> status verifikasi sebelumnya tidak berlaku lagi.
        if ($patient->isDirty(['nik', 'nomor_paspor'])) {
            $patient->nik_verified_at = null;
        }

        $sebelum = $patient->getRawOriginal();
        $patient->save();

        $changed = array_values(array_diff(array_keys($patient->getChanges()), ['updated_at', 'updated_by']));
        if ($changed !== []) {
            $perubahan = [];
            foreach ($changed as $kolom) {
                $perubahan[$kolom] = ['sebelum' => $sebelum[$kolom] ?? null, 'sesudah' => $patient->getRawOriginal($kolom)];
            }
            PatientUpdated::dispatch($patient, $changed, $updatedBy, $perubahan);
        }

        return $patient;
    }
}
