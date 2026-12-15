<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProcurementRequestItem extends Model
{
    protected $fillable = ['procurement_request_id', 'drug_product_id', 'satuan', 'jumlah_diminta', 'jumlah_diterima', 'jumlah_dialokasikan'];

    protected $casts = [
        'jumlah_diminta' => 'integer',
        'jumlah_diterima' => 'integer',
        'jumlah_dialokasikan' => 'integer',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(DrugProduct::class, 'drug_product_id');
    }
}
