<?php

namespace App\Models;

use App\Enums\Tarif\Penjamin;
use Illuminate\Database\Eloquent\Model;

class ClinicServiceTariff extends Model
{
    protected $fillable = ['clinic_service_id', 'penjamin', 'nominal', 'berlaku_mulai', 'berlaku_sampai', 'created_by'];

    protected $casts = [
        'penjamin' => Penjamin::class,
        'nominal' => 'decimal:2',
        'berlaku_mulai' => 'date',
        'berlaku_sampai' => 'date',
    ];
}
