<?php

namespace App\Models;

use App\Enums\Persediaan\StatusReservasi;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Penahanan stok manual pada satu lot. Tidak dihapus: dilepas dengan alasan. */
class StockReservation extends Model
{
    protected $fillable = ['stock_lot_id', 'jumlah', 'referensi_tipe', 'referensi_kode', 'catatan', 'status', 'created_by', 'dilepas_at', 'dilepas_by', 'alasan_lepas'];

    protected $casts = [
        'jumlah' => 'integer',
        'status' => StatusReservasi::class,
        'dilepas_at' => 'datetime',
    ];

    public function lot(): BelongsTo
    {
        return $this->belongsTo(StockLot::class, 'stock_lot_id');
    }

    public function pembuat(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function pelepas(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dilepas_by');
    }
}
