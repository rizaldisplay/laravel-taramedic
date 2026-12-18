<?php

namespace App\Models;

use App\Enums\Persediaan\StatusReservasi;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Keadaan lot (blokir) per gudang + produk + satuan + batch; saldo tetap dari stock_ledger. */
class StockLot extends Model
{
    protected $fillable = ['gudang', 'drug_product_id', 'satuan', 'nomor_batch', 'is_blocked', 'alasan_blokir', 'diblokir_at', 'diblokir_by', 'updated_by'];

    protected $casts = [
        'is_blocked' => 'boolean',
        'diblokir_at' => 'datetime',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(DrugProduct::class, 'drug_product_id');
    }

    public function reservasi(): HasMany
    {
        return $this->hasMany(StockReservation::class);
    }

    public function reservasiAktif(): HasMany
    {
        return $this->reservasi()->where('status', StatusReservasi::Aktif->value);
    }
}
