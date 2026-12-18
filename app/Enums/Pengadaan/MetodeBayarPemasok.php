<?php

namespace App\Enums\Pengadaan;

use App\Support\HasOptions;

/** supplier_payments.metode (disalin ke supplier_invoice_payments.metode); label = pilihan di frontend. */
enum MetodeBayarPemasok: string
{
    use HasOptions;

    case Transfer = 'transfer';
    case Tunai = 'tunai';
    case Giro = 'giro';
    case VirtualAccount = 'virtual_account';
    case Lainnya = 'lainnya';

    public function label(): string
    {
        return match ($this) {
            self::Transfer => 'Transfer Bank',
            self::Tunai => 'Tunai / Kas',
            self::Giro => 'Giro / Cek',
            self::VirtualAccount => 'Virtual Account',
            self::Lainnya => 'Lainnya',
        };
    }

    /** @return list<array{kode: string, label: string}> */
    public static function opsi(): array
    {
        return array_map(fn (self $m) => ['kode' => $m->value, 'label' => $m->label()], self::cases());
    }
}
