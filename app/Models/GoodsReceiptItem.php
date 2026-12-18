<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Satu batch dalam penerimaan barang. */
class GoodsReceiptItem extends Model
{
    protected $fillable = [
        'goods_receipt_id', 'purchase_order_item_id', 'drug_product_id', 'satuan', 'nomor_batch',
        'tanggal_kedaluwarsa', 'jumlah', 'harga_satuan',
    ];

    protected $casts = [
        'tanggal_kedaluwarsa' => 'date',
        'jumlah' => 'integer',
        'harga_satuan' => 'decimal:2',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(DrugProduct::class, 'drug_product_id');
    }

    public function itemPesanan(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderItem::class, 'purchase_order_item_id');
    }
}
