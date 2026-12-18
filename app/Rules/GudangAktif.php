<?php

namespace App\Rules;

use App\Models\Warehouse;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Gudang pada dokumen pengadaan harus gudang AKTIF di master (Persediaan > Gudang), dicocokkan tanpa peka huruf.
 * Saat mengubah dokumen, nilai yang tidak berubah tetap diterima walau gudangnya sudah diarsipkan.
 */
class GudangAktif implements ValidationRule
{
    public function __construct(private readonly ?string $sebelumnya = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || trim($value) === '') {
            return;
        }
        if ($this->sebelumnya !== null && mb_strtolower(trim($value)) === mb_strtolower($this->sebelumnya)) {
            return;
        }
        if (! Warehouse::query()->nama($value)->where('is_active', true)->exists()) {
            $fail('Gudang tidak terdaftar atau sudah diarsipkan. Pilih gudang aktif dari menu Persediaan > Gudang.');
        }
    }
}
