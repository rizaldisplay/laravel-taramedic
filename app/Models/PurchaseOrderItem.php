<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseOrderItem extends Model
{
    protected $fillable = ['purchase_order_id', 'drug_product_id', 'satuan', 'harga_satuan', 'jumlah_dipesan', 'jumlah_diterima'];

    protected $casts = [
        'harga_satuan' => 'decimal:2',
        'jumlah_dipesan' => 'integer',
        'jumlah_diterima' => 'integer',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(DrugProduct::class, 'drug_product_id');
    }
}
