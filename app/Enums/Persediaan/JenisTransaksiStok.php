<?php

namespace App\Enums\Persediaan;

use App\Enums\Approval\JenisDokumen;
use App\Support\HasOptions;

/** stock_documents.jenis; label = teks badge di frontend (Transaksi Stok). */
enum JenisTransaksiStok: string
{
    use HasOptions;

    case SaldoAwal = 'saldo_awal';
    case Pengeluaran = 'pengeluaran';
    case Transfer = 'transfer';
    case Opname = 'opname';
    case Koreksi = 'koreksi';
    case Pemusnahan = 'pemusnahan';

    public function label(): string
    {
        return match ($this) {
            self::SaldoAwal => 'Saldo awal',
            self::Pengeluaran => 'Pengeluaran stok',
            self::Transfer => 'Transfer gudang',
            self::Opname => 'Stok opname',
            self::Koreksi => 'Koreksi stok',
            self::Pemusnahan => 'Pemusnahan stok',
        };
    }

    public function prefix(): string
    {
        return match ($this) {
            self::SaldoAwal => 'OB',
            self::Pengeluaran => 'OUT',
            self::Transfer => 'TR',
            self::Opname => 'OP',
            self::Koreksi => 'ADJ',
            self::Pemusnahan => 'DSP',
        };
    }

    /** Jenis dokumen Pusat Persetujuan; null = diposting langsung. */
    public function jenisPersetujuan(): ?JenisDokumen
    {
        return match ($this) {
            self::Opname, self::Koreksi => JenisDokumen::PenyesuaianStok,
            self::Pemusnahan => JenisDokumen::PemusnahanObat,
            default => null,
        };
    }

    /** Baris dipilih dari lot yang sudah ada di gudang (bukan produk + batch baru). */
    public function berbasisLot(): bool
    {
        return $this !== self::SaldoAwal;
    }

    /** Lot harus layak (tidak diblokir/kedaluwarsa): pemakaian & perpindahan biasa. */
    public function wajibLotLayak(): bool
    {
        return in_array($this, [self::Pengeluaran, self::Transfer], true);
    }

    public function wajibAlasan(): bool
    {
        return in_array($this, [self::Koreksi, self::Pemusnahan], true);
    }
}
