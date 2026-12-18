<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Buku besar persediaan: satu baris per mutasi (jumlah bertanda). Hanya ditambah, tidak pernah diubah:
 * koreksi dicatat sebagai baris baru. Saldo = SUM(jumlah) per gudang/produk/satuan/batch.
 */
class StockLedger extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'stock_ledger';

    protected $fillable = [
        'gudang', 'drug_product_id', 'satuan', 'nomor_batch', 'tanggal_kedaluwarsa', 'jumlah',
        'jenis', 'sumber_type', 'sumber_id', 'user_id',
    ];

    protected $casts = [
        'tanggal_kedaluwarsa' => 'date',
        'jumlah' => 'integer',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(DrugProduct::class, 'drug_product_id');
    }
}
