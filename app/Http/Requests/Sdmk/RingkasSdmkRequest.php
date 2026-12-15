<?php

namespace App\Http\Requests\Sdmk;

use App\Enums\Patient\JenisKelamin;
use App\Enums\SdmkReferenceType as T;
use App\Enums\StatusSdmk;
use App\Models\Poli;
use App\Models\SdmkReference;
use Closure;
use Illuminate\Validation\Rule;

/**
 * Form roster Data SDMK.
 *  - POST /sdmk/ringkas : pendaftaran ringkas (draf). Identitas lain dilengkapi di halaman detail.
 *  - PATCH /sdmk/{id}/ringkas : ubah nama & gelar, profesi, unit, status keaktifan.
 * Profesi/kompetensi/unit berupa teks bebas dari formulir; dicocokkan ke referensi aktif (nilai atau label, tanpa
 * membedakan huruf besar/kecil) dan ditolak bila tidak ditemukan.
 */
class RingkasSdmkRequest extends SdmkRequest
{
    private ?SdmkReference $profesiRef = null;

    private ?SdmkReference $kompetensiRef = null;

    private ?Poli $poliRef = null;

    private function membuat(): bool
    {
        return $this->isMethod('post');
    }

    public function rules(): array
    {
        $buat = $this->membuat();

        return [
            'nama' => ['required', 'string', 'min:3', 'max:200'],
            'nik' => $buat ? ['required', 'digits:16'] : ['prohibited'],
            'jenisKelamin' => $buat ? ['required', Rule::enum(JenisKelamin::class)] : ['prohibited'],
            'profesi' => ['required', 'string', 'max:255', $this->cocokReferensi(T::Profesi, 'profesiRef')],
            'kompetensi' => $buat ? ['nullable', 'string', 'max:255', $this->cocokReferensi(T::KompetensiUtama, 'kompetensiRef')] : ['prohibited'],
            'unit' => ['nullable', 'string', 'max:255', $this->cocokUnit()],
            'nomorStr' => $buat ? ['nullable', 'string', 'max:60', 'regex:/^[A-Za-z0-9.\/\- ]+$/'] : ['prohibited'],
            'status' => $buat ? ['prohibited'] : ['required', Rule::enum(StatusSdmk::class)],
        ];
    }

    public function attributes(): array
    {
        return [
            'nama' => 'Nama lengkap', 'nik' => 'NIK', 'jenisKelamin' => 'Jenis kelamin', 'profesi' => 'Profesi',
            'kompetensi' => 'Kompetensi', 'unit' => 'Unit/Poli', 'nomorStr' => 'Nomor STR', 'status' => 'Status keaktifan',
        ];
    }

    private function cocokReferensi(T $type, string $simpan): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($type, $simpan) {
            $v = mb_strtolower(trim((string) $value));
            $ref = SdmkReference::query()->where('type', $type->value)->where('is_active', true)
                ->where(fn ($q) => $q->whereRaw('LOWER(value) = ?', [$v])->orWhereRaw('LOWER(label) = ?', [$v]))
                ->first();

            if (! $ref) {
                $fail(':attribute tidak ada di referensi. Pilih dari daftar yang tersedia.');

                return;
            }
            $this->{$simpan} = $ref;
        };
    }

    private function cocokUnit(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            $v = mb_strtolower(trim((string) $value));
            $poli = Poli::query()->where('is_active', true)
                ->where(fn ($q) => $q->whereRaw('LOWER(name) = ?', [$v])->orWhereRaw('LOWER(kode) = ?', [$v]))
                ->first();

            if (! $poli) {
                $fail(':attribute tidak ditemukan atau tidak aktif.');

                return;
            }
            $this->poliRef = $poli;
        };
    }

    /** @return array<string, mixed> */
    public function ringkas(): array
    {
        $v = $this->validated();

        return [
            'nama' => $v['nama'],
            'nik' => $v['nik'] ?? null,
            'jenisKelamin' => $v['jenisKelamin'] ?? null,
            'profesi' => $this->profesiRef->value,
            'jenisSdmk' => $this->profesiRef->parent_value,
            'kompetensi' => $this->kompetensiRef?->value,
            'poliId' => $this->poliRef?->id,
            'nomorStr' => $v['nomorStr'] ?? null,
            'status' => $v['status'] ?? null,
        ];
    }
}
