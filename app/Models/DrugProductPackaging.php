<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Konversi kemasan: 1 `satuan` (Strip, Box, ...) = `isi` satuan dasar produk. */
class DrugProductPackaging extends Model
{
    protected $fillable = ['drug_product_id', 'satuan', 'kode', 'isi', 'is_active'];

    protected $casts = ['isi' => 'integer', 'is_active' => 'boolean'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(DrugProduct::class, 'drug_product_id');
    }
}
