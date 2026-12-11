<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LabReferenceRange extends Model
{
    protected $fillable = ['lab_test_id', 'kelompok', 'nilai_normal', 'batas_bawah', 'batas_atas', 'satuan', 'nilai_kritis', 'urutan'];

    protected $casts = ['batas_bawah' => 'float', 'batas_atas' => 'float', 'urutan' => 'integer'];
}
