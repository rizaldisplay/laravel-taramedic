<?php

namespace App\Http\Requests\Perangkat;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Filter daftar Manajemen Perangkat Pegawai (perangkat, sesi, riwayat login, audit). */
class ListPerangkatPegawaiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('devices.manage') ?? false;
    }

    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['aktif', 'tidak_aktif', 'diblokir'])],
            'hasil' => ['nullable', Rule::in(['berhasil', 'gagal', 'diblokir'])],
            'dari' => ['nullable', 'date_format:Y-m-d'],
            'sampai' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:dari'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'between:1,100'],
        ];
    }

    public function attributes(): array
    {
        return ['q' => 'pencarian', 'dari' => 'tanggal awal', 'sampai' => 'tanggal akhir', 'limit' => 'jumlah per halaman'];
    }

    public function term(): string
    {
        return trim((string) $this->validated('q'));
    }

    public function filter(string $kunci): ?string
    {
        $nilai = $this->validated($kunci);

        return $nilai === null || $nilai === '' ? null : (string) $nilai;
    }

    public function pageNumber(): int
    {
        return (int) ($this->validated('page') ?? 1);
    }

    public function perPage(): int
    {
        return (int) ($this->validated('limit') ?? 10);
    }
}
