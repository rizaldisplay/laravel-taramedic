<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierReturnItem extends Model
{
    protected $fillable = [
        'supplier_return_id', 'goods_receipt_item_id', 'drug_product_id', 'satuan', 'nomor_batch',
        'tanggal_kedaluwarsa', 'jumlah', 'alasan',
    ];

    protected $casts = [
        'tanggal_kedaluwarsa' => 'date',
        'jumlah' => 'integer',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(DrugProduct::class, 'drug_product_id');
    }

    public function retur(): BelongsTo
    {
        return $this->belongsTo(SupplierReturn::class, 'supplier_return_id');
    }

    public function itemPenerimaan(): BelongsTo
    {
        return $this->belongsTo(GoodsReceiptItem::class, 'goods_receipt_item_id');
    }
}
