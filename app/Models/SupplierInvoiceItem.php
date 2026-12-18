<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Satu baris penerimaan (batch) yang ditagih dalam faktur pemasok. */
class SupplierInvoiceItem extends Model
{
    protected $fillable = [
        'supplier_invoice_id', 'goods_receipt_item_id', 'drug_product_id', 'satuan', 'nomor_batch', 'jumlah', 'harga_satuan',
    ];

    protected $casts = [
        'jumlah' => 'integer',
        'harga_satuan' => 'decimal:2',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(DrugProduct::class, 'drug_product_id');
    }

    public function faktur(): BelongsTo
    {
        return $this->belongsTo(SupplierInvoice::class, 'supplier_invoice_id');
    }

    public function itemPenerimaan(): BelongsTo
    {
        return $this->belongsTo(GoodsReceiptItem::class, 'goods_receipt_item_id');
    }
}
