<?php

namespace App\Enums\Persediaan;

use App\Support\HasOptions;

/** Nilai disimpan di warehouses.tipe; label = teks yang tampil di frontend (Persediaan > Gudang). */
enum TipeGudang: string
{
    use HasOptions;

    case Farmasi = 'farmasi';
    case GudangUtama = 'gudang_utama';
    case DepoUnit = 'depo_unit';
    case Umum = 'umum';

    public function label(): string
    {
        return match ($this) {
            self::Farmasi => 'Depo Farmasi',
            self::GudangUtama => 'Gudang Utama',
            self::DepoUnit => 'Depo Unit',
            self::Umum => 'Gudang Umum',
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function opsi(): array
    {
        return array_map(fn (self $t) => ['value' => $t->value, 'label' => $t->label()], self::cases());
    }
}
