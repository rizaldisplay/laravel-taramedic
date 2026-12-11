<?php

namespace App\Support\Fhir;

use App\Enums\Patient\AlasanNonaktif;
use App\Enums\Patient\JenisIdentitas;
use App\Enums\Patient\JenisKelamin;
use App\Models\Patient;
use App\Support\NikStructure;

/**
 * Representasi FHIR R4 `Patient` sesuai profil SATUSEHAT (Kemenkes).
 *
 * Identifier: NIK (WNI), paspor (WNA), KK; nomor IHS diisi setelah pasien ditemukan
 * di Master Patient Index SATUSEHAT. Alamat memakai extension administrativeCode
 * (kode Kemendagri tanpa titik) dan rt/rw.
 *
 * Belum ada pengiriman: kelas ini membentuk payload & melaporkan kendala (blockers)
 * serta peringatan (warnings). Cocokkan dengan playbook SATUSEHAT terbaru sebelum sinkronisasi.
 */
final class PatientFhirMapper
{
    public const NIK_SYSTEM = 'https://fhir.kemkes.go.id/id/nik';

    public const PASPOR_SYSTEM = 'https://fhir.kemkes.go.id/id/paspor';

    public const KK_SYSTEM = 'https://fhir.kemkes.go.id/id/kk';

    public const IHS_SYSTEM = 'https://fhir.kemkes.go.id/id/ihs-number';

    public const EXT_BASE = 'https://fhir.kemkes.go.id/r4/StructureDefinition/';

    public const STATUS_TERHUBUNG = 'terhubung';

    public const STATUS_SIAP = 'siap';

    public const STATUS_PERLU_DILENGKAPI = 'perlu_dilengkapi';

    /** @return array<string, mixed> */
    public function toResource(Patient $p): array
    {
        $resource = [
            'resourceType' => 'Patient',
            'meta' => ['profile' => ['https://fhir.kemkes.go.id/r4/StructureDefinition/Patient']],
            'identifier' => $this->identifiers($p),
            'active' => (bool) $p->is_active,
            'name' => [['use' => 'official', 'text' => $p->nama_lengkap]],
            'telecom' => array_values(array_filter([
                $p->nomor_hp ? ['system' => 'phone', 'value' => $p->nomor_hp, 'use' => 'mobile'] : null,
                $p->email ? ['system' => 'email', 'value' => $p->email, 'use' => 'home'] : null,
            ])),
            'gender' => $p->jenis_kelamin === JenisKelamin::Perempuan ? 'female' : 'male',
            'birthDate' => $p->tanggal_lahir?->format('Y-m-d'),
            'address' => [$this->address($p)],
            'multipleBirthInteger' => 0,
            'communication' => [[
                'language' => [
                    'coding' => [['system' => 'urn:ietf:bcp:47', 'code' => 'id-ID', 'display' => 'Indonesian']],
                    'text' => $p->bahasa ?: 'Indonesia',
                ],
                'preferred' => true,
            ]],
            'extension' => array_values(array_filter([
                $p->tempat_lahir ? [
                    'url' => self::EXT_BASE.'birthPlace',
                    'valueAddress' => ['city' => $p->tempat_lahir, 'country' => 'ID'],
                ] : null,
                [
                    'url' => self::EXT_BASE.'citizenshipStatus',
                    'valueCode' => $p->kewarganegaraan === 'WNA' ? 'WNA' : 'WNI',
                ],
            ])),
        ];

        if ($marital = $this->maritalStatus($p->status_perkawinan)) {
            $resource['maritalStatus'] = ['coding' => [[
                'system' => 'http://terminology.hl7.org/CodeSystem/v3-MaritalStatus',
                'code' => $marital[0],
                'display' => $marital[1],
            ]], 'text' => $marital[1]];
        }

        if ($p->nama_kontak_darurat) {
            $resource['contact'] = [array_filter([
                'relationship' => [['coding' => [[
                    'system' => 'http://terminology.hl7.org/CodeSystem/v2-0131',
                    'code' => 'C',
                    'display' => 'Emergency Contact',
                ]], 'text' => $p->hubungan_kontak_darurat]],
                'name' => ['use' => 'official', 'text' => $p->nama_kontak_darurat],
                'telecom' => $p->nomor_hp_kontak_darurat
                    ? [['system' => 'phone', 'value' => $p->nomor_hp_kontak_darurat, 'use' => 'mobile']]
                    : null,
            ])];
        }

        if ($p->alasan_nonaktif === AlasanNonaktif::Meninggal->value) {
            $resource['deceasedBoolean'] = true;
        }

        return $resource;
    }

    /**
     * Kendala yang membuat pencarian/pendaftaran ke SATUSEHAT pasti gagal (kosong = siap).
     *
     * @return list<string>
     */
    public function missing(Patient $p): array
    {
        $out = [];

        if ($p->jenis_identitas === JenisIdentitas::Nik) {
            if (! NikStructure::isValid($p->nik)) {
                $out[] = 'NIK tidak valid (harus 16 digit dengan kode wilayah & tanggal lahir yang benar).';
            }
        } elseif ($p->jenis_identitas === JenisIdentitas::Wna) {
            if (! $p->nomor_paspor) {
                $out[] = 'Nomor paspor belum diisi.';
            }
        } else {
            $out[] = 'Pasien belum memiliki NIK. SATUSEHAT mencocokkan pasien lewat NIK (WNI) atau paspor (WNA).';
        }

        if (trim((string) $p->nama_lengkap) === '') {
            $out[] = 'Nama lengkap belum diisi.';
        }
        if ($p->tanggal_lahir === null) {
            $out[] = 'Tanggal lahir belum diisi.';
        }
        if ($p->jenis_kelamin === null) {
            $out[] = 'Jenis kelamin belum diisi.';
        }

        // Alamat administratif wajib untuk pendaftaran pasien baru di SATUSEHAT (WNI).
        if ($p->jenis_identitas !== JenisIdentitas::Wna) {
            if (trim((string) $p->alamat_lengkap) === '') {
                $out[] = 'Alamat lengkap belum diisi.';
            }
            if (! $p->province_code || ! $p->regency_code || ! $p->district_code || ! $p->village_code) {
                $out[] = 'Kode wilayah (provinsi s.d. kelurahan) belum lengkap.';
            }
        }

        return $out;
    }

    /**
     * Data yang tidak menggagalkan pengiriman, tetapi sebaiknya diperiksa/dilengkapi.
     *
     * @return list<string>
     */
    public function warnings(Patient $p): array
    {
        $out = [];

        if ($p->jenis_identitas === JenisIdentitas::Nik && $p->nik && NikStructure::isValid($p->nik)) {
            if (NikStructure::mismatch($p->nik, $p->tanggal_lahir, $p->jenis_kelamin)) {
                $out[] = 'Tanggal lahir atau jenis kelamin tidak cocok dengan struktur NIK. Periksa kembali dengan KTP/KK.';
            }
            if ($p->province_code && substr($p->nik, 0, 2) !== $this->digits($p->province_code)) {
                $out[] = 'Kode provinsi pada NIK berbeda dengan provinsi domisili (wajar bila pasien pindah domisili).';
            }
        }
        if (! $p->nomor_hp) {
            $out[] = 'Nomor HP belum diisi.';
        }
        if (! $p->status_perkawinan) {
            $out[] = 'Status perkawinan belum diisi.';
        }
        if (! $p->nama_kontak_darurat) {
            $out[] = 'Kontak darurat belum diisi.';
        }
        if ($p->jenis_identitas === JenisIdentitas::Nik && ! $p->nik_verified_at) {
            $out[] = 'NIK belum diverifikasi ke Dukcapil/SATUSEHAT.';
        }

        return $out;
    }

    /** terhubung (punya IHS) | siap | perlu_dilengkapi */
    public function status(Patient $p): string
    {
        if ($p->ihs_number) {
            return self::STATUS_TERHUBUNG;
        }

        return $this->missing($p) === [] ? self::STATUS_SIAP : self::STATUS_PERLU_DILENGKAPI;
    }

    /** @return list<array<string, string>> */
    private function identifiers(Patient $p): array
    {
        $ids = [];
        if ($p->ihs_number) {
            $ids[] = ['use' => 'official', 'system' => self::IHS_SYSTEM, 'value' => $p->ihs_number];
        }
        if ($p->jenis_identitas === JenisIdentitas::Nik && $p->nik) {
            $ids[] = ['use' => 'official', 'system' => self::NIK_SYSTEM, 'value' => $p->nik];
        }
        if ($p->jenis_identitas === JenisIdentitas::Wna && $p->nomor_paspor) {
            $ids[] = ['use' => 'official', 'system' => self::PASPOR_SYSTEM, 'value' => $p->nomor_paspor];
        }
        if ($p->nomor_kk) {
            $ids[] = ['use' => 'official', 'system' => self::KK_SYSTEM, 'value' => $p->nomor_kk];
        }

        return $ids;
    }

    /** @return array<string, mixed> */
    private function address(Patient $p): array
    {
        $admin = array_values(array_filter([
            $p->province_code ? ['url' => 'province', 'valueCode' => $this->digits($p->province_code)] : null,
            $p->regency_code ? ['url' => 'city', 'valueCode' => $this->digits($p->regency_code)] : null,
            $p->district_code ? ['url' => 'district', 'valueCode' => $this->digits($p->district_code)] : null,
            $p->village_code ? ['url' => 'village', 'valueCode' => $this->digits($p->village_code)] : null,
            $p->rt ? ['url' => 'rt', 'valueCode' => (string) $p->rt] : null,
            $p->rw ? ['url' => 'rw', 'valueCode' => (string) $p->rw] : null,
        ]));

        return array_filter([
            'use' => 'home',
            'line' => $p->alamat_lengkap ? [$p->alamat_lengkap] : null,
            'city' => $p->regency_name,
            'postalCode' => $p->kode_pos,
            'country' => 'ID',
            'extension' => $admin ? [[
                'url' => self::EXT_BASE.'administrativeCode',
                'extension' => $admin,
            ]] : null,
        ]);
    }

    /** @return array{0: string, 1: string}|null */
    private function maritalStatus(?string $status): ?array
    {
        return match ($status) {
            'Belum Kawin' => ['S', 'Never Married'],
            'Kawin' => ['M', 'Married'],
            'Cerai Hidup' => ['D', 'Divorced'],
            'Cerai Mati' => ['W', 'Widowed'],
            default => null,
        };
    }

    private function digits(?string $code): string
    {
        return preg_replace('/\D/', '', (string) $code);
    }
}
