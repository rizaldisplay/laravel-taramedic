<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Mapping produk (drug_products) ke pemasok: harga beli per satuan, MOQ, lead time. */
class SupplierProduct extends Model
{
    protected $fillable = ['supplier_id', 'drug_product_id', 'satuan', 'harga_beli', 'moq', 'lead_time_hari', 'is_active', 'created_by', 'updated_by'];

    protected $casts = [
        'harga_beli' => 'decimal:2',
        'moq' => 'integer',
        'lead_time_hari' => 'integer',
        'is_active' => 'boolean',
    ];

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(DrugProduct::class, 'drug_product_id');
    }
}
