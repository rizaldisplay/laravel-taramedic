<?php

namespace App\Http\Requests;

use App\DTOs\Registrasi\VisitData;
use App\Enums\Masterdata\Loket\TipeLoket;
use App\Enums\Patient\CaraMasuk;
use App\Enums\Patient\JenisLayanan;
use App\Enums\Patient\JenisPembayaran;
use App\Enums\Patient\Penjamin;
use App\Enums\Patient\Prioritas;
use App\Enums\QueueTicketStatus;
use App\Models\Doctor;
use App\Models\QueueTicket;
use App\Models\Visit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Kunci input camelCase sesuai payload frontend (lihat visitSlice.registerVisit).
 * Enum memakai App\Enums\Patient\* — sama dengan opsi dropdown (VisitService::options),
 * VisitData, dan cast model Visit.
 */
class StoreVisitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Visit::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'patientId' => ['required', 'integer', Rule::exists('patients', 'id')->where('is_active', true)],
            'poliId' => ['required', 'integer', Rule::exists('polis', 'id')->where('is_active', true)],
            // Dokter harus: aktif, bertugas di poli terpilih, dan (bila terhubung ke SDMK) berizin & ditempatkan.
            'dokterId' => ['required', 'integer', function (string $attribute, mixed $value, \Closure $fail) {
                $ok = Doctor::query()->available()
                    ->whereKey($value)
                    ->where('doctors.poli_id', $this->input('poliId'))
                    ->exists();

                if (! $ok) {
                    $fail(':attribute tidak tersedia di poli ini (nonaktif, izin berakhir, atau tidak ditempatkan).');
                }
            }],
            'jenisLayanan' => ['required', Rule::enum(JenisLayanan::class)],
            'caraMasuk' => ['required', Rule::enum(CaraMasuk::class)],
            'penjamin' => ['required', Rule::enum(Penjamin::class)],
            'jenisPembayaran' => ['required', Rule::enum(JenisPembayaran::class)],
            'prioritas' => ['required', Rule::enum(Prioritas::class)],
            // Loket harus aktif dan bertipe Ruang Pendaftaran (master Loket / Counter).
            'loketId' => ['required', 'integer', Rule::exists('counters', 'id')->where('is_active', true)->where('tipe', TipeLoket::Pendaftaran->value)],
            'lokasiId' => ['required', 'integer', Rule::exists('service_locations', 'id')->where('is_active', true)->whereNotIn('tipe', ['Gedung', 'Lantai'])],
            // Tiket antrean asal (opsional): harus tiket hari ini yang sedang dilayani di loket ini.
            'tiketId' => ['nullable', 'string', 'regex:/^\d{1,18}$/', function (string $attribute, mixed $value, \Closure $fail) {
                $ok = QueueTicket::query()
                    ->whereKey((int) $value)
                    ->whereDate('queue_date', today())
                    ->where('status', QueueTicketStatus::Serving->value)
                    ->where('counter_id', (int) $this->input('loketId'))
                    ->exists();

                if (! $ok) {
                    $fail('Antrean tidak sedang dilayani di loket ini. Tandai HADIR terlebih dahulu.');
                }
            }],
        ];
    }

    public function attributes(): array
    {
        return [
            'patientId' => 'Pasien',
            'poliId' => 'Poli/unit tujuan',
            'dokterId' => 'Dokter / nakes',
            'jenisLayanan' => 'Jenis layanan',
            'caraMasuk' => 'Cara masuk',
            'penjamin' => 'Penjamin',
            'jenisPembayaran' => 'Jenis pembayaran',
            'prioritas' => 'Prioritas',
            'loketId' => 'Loket pendaftaran',
            'lokasiId' => 'Lokasi pelayanan',
            'tiketId' => 'Tiket antrean',
        ];
    }

    public function messages(): array
    {
        return [
            'required' => ':attribute wajib dipilih.',
            'exists' => ':attribute tidak valid.',
            'patientId.exists' => 'Pasien tidak ditemukan atau berstatus tidak aktif.',
            'regex' => ':attribute tidak valid.',
            'in' => ':attribute tidak valid.',
            'enum' => ':attribute tidak valid.',
        ];
    }

    public function toData(): VisitData
    {
        return VisitData::fromArray($this->validated());
    }
}
