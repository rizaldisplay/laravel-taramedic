<?php

namespace App\Http\Requests\SaldoBatch;

use App\Models\StockLot;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Aksi pada satu lot (kunci: gudang, produkId, satuan, nomorBatch).
 * POST /saldo-batch/blokir | /saldo-batch/buka-blokir: + alasan.
 * POST /saldo-batch/reservasi: + jumlah, referensiTipe, referensiKode, catatan?.
 */
class LotRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', StockLot::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        foreach (['alasan', 'referensiTipe', 'referensiKode', 'catatan'] as $k) {
            if (is_string($this->input($k))) {
                $this->merge([$k => trim($this->input($k)) === '' ? null : trim($this->input($k))]);
            }
        }
    }

    public function rules(): array
    {
        $reservasi = str_ends_with($this->path(), 'reservasi');

        return [
            'gudang' => ['required', 'string', 'max:100'],
            'produkId' => ['required', 'integer'],
            'satuan' => ['required', 'string', 'max:30'],
            'nomorBatch' => ['required', 'string', 'max:60'],
            'alasan' => [$reservasi ? 'prohibited' : 'required', 'string', 'min:5', 'max:500'],
            'jumlah' => [$reservasi ? 'required' : 'prohibited', 'integer', 'min:1', 'max:1000000'],
            'referensiTipe' => [$reservasi ? 'required' : 'prohibited', 'string', 'max:50'],
            'referensiKode' => [$reservasi ? 'required' : 'prohibited', 'string', 'max:60'],
            'catatan' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function attributes(): array
    {
        return ['alasan' => 'Alasan', 'jumlah' => 'Jumlah', 'referensiTipe' => 'Tipe referensi', 'referensiKode' => 'Kode referensi', 'catatan' => 'Catatan'];
    }

    public function messages(): array
    {
        return [
            'required' => ':attribute wajib diisi.',
            'min' => ':attribute minimal :min.',
            'alasan.min' => 'Alasan minimal 5 karakter.',
            'max' => ':attribute maksimal :max.',
            'integer' => ':attribute harus berupa angka bulat.',
            'prohibited' => ':attribute tidak dipakai untuk aksi ini.',
        ];
    }

    /** @return array{gudang: string, produkId: int, satuan: string, nomorBatch: string} */
    public function kunci(): array
    {
        $v = $this->validated();

        return ['gudang' => $v['gudang'], 'produkId' => (int) $v['produkId'], 'satuan' => $v['satuan'], 'nomorBatch' => $v['nomorBatch']];
    }

    /** @return array{jumlah: int, referensiTipe: string, referensiKode: string, catatan: ?string} */
    public function reservasi(): array
    {
        $v = $this->validated();

        return ['jumlah' => (int) $v['jumlah'], 'referensiTipe' => $v['referensiTipe'], 'referensiKode' => $v['referensiKode'], 'catatan' => $v['catatan'] ?? null];
    }
}
