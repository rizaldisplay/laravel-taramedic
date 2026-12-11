<?php

namespace App\Http\Requests\Referral;

use App\Enums\Referral\ReferralDirection;
use App\Enums\Referral\ReferralPriority;
use App\Enums\Referral\ReferralStatus;
use App\Models\Doctor;
use App\Models\Referral;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreReferralRequest extends FormRequest
{
    /** ICD-10 WHO: huruf + 2 digit, opsional titik + 1–4 karakter (mis. J18.9, E11.65). */
    public const REGEX_ICD10 = '/^[A-Z][0-9]{2}(\.[0-9A-Z]{1,4})?$/';

    public function authorize(): bool
    {
        return $this->user()?->can('create', Referral::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('diagnosisKode'))) {
            $this->merge(['diagnosisKode' => strtoupper(trim($this->input('diagnosisKode')))]);
        }
    }

    public function rules(): array
    {
        $keluar = $this->input('arah') === ReferralDirection::Keluar->value;
        $masuk = $this->input('arah') === ReferralDirection::Masuk->value;

        return [
            'arah' => ['required', Rule::enum(ReferralDirection::class)],
            'patientId' => ['required', 'integer', Rule::exists('patients', 'id')->where('is_active', true)],
            'poliId' => [$masuk ? 'required' : 'nullable', 'integer', Rule::exists('polis', 'id')->where('is_active', true)],
            'dokterId' => [$keluar ? 'required' : 'nullable', 'integer', function (string $a, mixed $v, \Closure $fail) {
                if (! Doctor::query()->available()->whereKey($v)->exists()) {
                    $fail('Dokter perujuk tidak aktif atau izinnya tidak berlaku.');
                }
            }],
            'visitId' => ['nullable', 'integer', Rule::exists('visits', 'id')->where('patient_id', (int) $this->input('patientId'))],

            'faskesNama' => ['required', 'string', 'max:150'],
            'faskesKode' => ['nullable', 'string', 'regex:/^[A-Za-z0-9.\-]{3,20}$/'],
            'faskesIhs' => ['nullable', 'string', 'regex:/^[A-Za-z0-9\-]{8,64}$/'],
            'dokterEksternal' => ['nullable', 'string', 'max:150'],
            'layananTujuan' => [$keluar ? 'required' : 'nullable', 'string', 'max:150'],
            'nomorSuratAsal' => ['nullable', 'string', 'max:60'],

            'tanggalRujukan' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'tanggalDiterima' => [$masuk ? 'required' : 'prohibited', 'date_format:Y-m-d', 'after_or_equal:tanggalRujukan', 'before_or_equal:today'],
            'tanggalRencana' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:tanggalRujukan'],
            'prioritas' => ['required', Rule::enum(ReferralPriority::class)],

            'diagnosisKode' => [$keluar ? 'required' : 'nullable', 'string', 'regex:'.self::REGEX_ICD10],
            'diagnosisNama' => [$keluar ? 'required' : 'nullable', 'required_with:diagnosisKode', 'string', 'max:255'],
            'alasan' => ['required', 'string', 'min:5', 'max:1000'],
            'catatan' => ['nullable', 'string', 'max:500'],

            // Rujukan balik: menjawab rujukan arah berlawanan milik pasien yang sama.
            'rujukanAsalId' => ['nullable', 'integer', function (string $a, mixed $v, \Closure $fail) {
                $asal = Referral::query()->find($v);
                $ok = $asal
                    && $asal->patient_id === (int) $this->input('patientId')
                    && $asal->arah->value !== $this->input('arah')
                    && ! in_array($asal->status, [ReferralStatus::Ditolak, ReferralStatus::Dibatalkan], true);
                if (! $ok) {
                    $fail('Rujukan asal tidak valid untuk rujukan balik pasien ini.');
                }
            }],
        ];
    }

    public function attributes(): array
    {
        return [
            'arah' => 'Arah rujukan', 'patientId' => 'Pasien', 'poliId' => 'Unit/poli', 'dokterId' => 'Dokter perujuk',
            'visitId' => 'Kunjungan', 'faskesNama' => 'Nama fasilitas', 'faskesKode' => 'Kode faskes',
            'faskesIhs' => 'ID SATUSEHAT faskes', 'dokterEksternal' => 'Dokter', 'layananTujuan' => 'Layanan/spesialis tujuan',
            'nomorSuratAsal' => 'Nomor surat asal', 'tanggalRujukan' => 'Tanggal rujukan', 'tanggalDiterima' => 'Tanggal diterima',
            'tanggalRencana' => 'Rencana tanggal layanan', 'prioritas' => 'Prioritas', 'diagnosisKode' => 'Kode ICD-10',
            'diagnosisNama' => 'Nama diagnosis', 'alasan' => 'Alasan / ringkasan klinis', 'catatan' => 'Catatan',
        ];
    }

    public function messages(): array
    {
        return [
            'required' => ':attribute wajib diisi.',
            'exists' => ':attribute tidak valid.',
            'patientId.exists' => 'Pasien tidak ditemukan atau berstatus tidak aktif.',
            'visitId.exists' => 'Kunjungan tidak ditemukan untuk pasien ini.',
            'diagnosisKode.regex' => 'Kode ICD-10 tidak valid (contoh: J18.9).',
            'faskesKode.regex' => 'Kode faskes hanya huruf, angka, titik, atau tanda hubung (3–20 karakter).',
            'faskesIhs.regex' => 'ID SATUSEHAT faskes tidak valid.',
            'before_or_equal' => ':attribute tidak boleh setelah hari ini.',
            'tanggalDiterima.prohibited' => 'Tanggal diterima hanya untuk rujukan masuk.',
        ];
    }

    /** @return array<string, mixed> kolom tabel referrals */
    public function attrs(): array
    {
        $v = $this->validated();
        $s = fn (string $k) => isset($v[$k]) && trim((string) $v[$k]) !== '' ? trim((string) $v[$k]) : null;

        return [
            'arah' => $v['arah'],
            'patient_id' => (int) $v['patientId'],
            'poli_id' => $v['poliId'] ?? null,
            'doctor_id' => $v['dokterId'] ?? null,
            'visit_id' => $v['visitId'] ?? null,
            'faskes_nama' => $s('faskesNama'),
            'faskes_kode' => $s('faskesKode'),
            'faskes_ihs' => $s('faskesIhs'),
            'dokter_eksternal' => $s('dokterEksternal'),
            'layanan_tujuan' => $s('layananTujuan'),
            'nomor_surat_asal' => $s('nomorSuratAsal'),
            'tanggal_rujukan' => $v['tanggalRujukan'],
            'tanggal_diterima' => $v['tanggalDiterima'] ?? null,
            'tanggal_rencana' => $v['tanggalRencana'] ?? null,
            'prioritas' => $v['prioritas'],
            'diagnosis_kode' => $s('diagnosisKode'),
            'diagnosis_nama' => $s('diagnosisNama'),
            'alasan' => $s('alasan'),
            'catatan' => $s('catatan'),
            'rujukan_asal_id' => $v['rujukanAsalId'] ?? null,
        ];
    }
}
