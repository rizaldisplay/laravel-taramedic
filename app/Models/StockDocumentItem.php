<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockDocumentItem extends Model
{
    protected $fillable = ['stock_document_id', 'drug_product_id', 'satuan', 'nomor_batch', 'tanggal_kedaluwarsa', 'jumlah', 'stok_fisik', 'stok_sistem', 'harga_satuan', 'alasan'];

    protected $casts = [
        'tanggal_kedaluwarsa' => 'date',
        'jumlah' => 'integer',
        'stok_fisik' => 'integer',
        'stok_sistem' => 'integer',
        'harga_satuan' => 'decimal:2',
    ];

    public function dokumen(): BelongsTo
    {
        return $this->belongsTo(StockDocument::class, 'stock_document_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(DrugProduct::class, 'drug_product_id');
    }
}
