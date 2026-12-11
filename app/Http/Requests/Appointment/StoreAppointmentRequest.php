<?php

namespace App\Http\Requests\Appointment;

use App\Enums\Appointment\AppointmentType;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Services\Appointment\AppointmentService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAppointmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Appointment::class) ?? false;
    }

    public function rules(): array
    {
        $horizon = now()->addDays(AppointmentService::HORIZON_HARI)->toDateString();

        return [
            'patientId' => ['required', 'integer', Rule::exists('patients', 'id')->where('is_active', true)],
            'poliId' => ['required', 'integer', Rule::exists('polis', 'id')->where('is_active', true)],
            'dokterId' => ['required', 'integer', function (string $attribute, mixed $value, \Closure $fail) {
                $ok = Doctor::query()->available()->whereKey($value)
                    ->where('doctors.poli_id', $this->input('poliId'))->exists();
                if (! $ok) {
                    $fail('Dokter tidak tersedia di poli ini.');
                }
            }],
            'lokasiId' => ['nullable', 'integer', Rule::exists('service_locations', 'id')->where('is_active', true)->whereNotIn('tipe', ['Gedung', 'Lantai'])],
            'jenis' => ['required', Rule::enum(AppointmentType::class)],
            'tanggal' => ['required', 'date_format:Y-m-d', 'after_or_equal:today', 'before_or_equal:'.$horizon],
            'jamMulai' => ['required', 'date_format:H:i'],
            'catatan' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function attributes(): array
    {
        return [
            'patientId' => 'Pasien', 'poliId' => 'Poli', 'dokterId' => 'Dokter', 'lokasiId' => 'Lokasi pelayanan',
            'jenis' => 'Jenis kunjungan', 'tanggal' => 'Tanggal', 'jamMulai' => 'Slot waktu', 'catatan' => 'Catatan',
        ];
    }

    public function messages(): array
    {
        return [
            'required' => ':attribute wajib diisi.',
            'exists' => ':attribute tidak valid.',
            'patientId.exists' => 'Pasien tidak ditemukan atau berstatus tidak aktif.',
            'tanggal.after_or_equal' => 'Tanggal tidak boleh sebelum hari ini.',
            'tanggal.before_or_equal' => 'Jadwal paling jauh 12 bulan ke depan.',
        ];
    }

    /** @return array{patientId:int, poliId:int, dokterId:int, lokasiId:?int, jenis:AppointmentType, tanggal:string, jamMulai:string, catatan:?string} */
    public function toData(): array
    {
        $v = $this->validated();

        return [
            'patientId' => (int) $v['patientId'],
            'poliId' => (int) $v['poliId'],
            'dokterId' => (int) $v['dokterId'],
            'lokasiId' => isset($v['lokasiId']) ? (int) $v['lokasiId'] : null,
            'jenis' => AppointmentType::from($v['jenis']),
            'tanggal' => $v['tanggal'],
            'jamMulai' => $v['jamMulai'],
            'catatan' => isset($v['catatan']) ? trim($v['catatan']) ?: null : null,
        ];
    }
}
