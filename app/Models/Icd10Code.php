<?php

namespace App\Models;

use App\Enums\Diagnosis\StatusMapping;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Master diagnosis ICD-10. `nama` = display resmi WHO (Coding.display SATUSEHAT).
 *
 * @property bool|null $punya_subkode hanya ada bila diambil lewat scope withPunyaSubkode()
 */
class Icd10Code extends Model
{
    protected $table = 'icd10_codes';

    /** Literal saja (tanpa input pengguna). `||` didukung PostgreSQL & SQLite. */
    private const SQL_PUNYA_SUBKODE = 'CASE WHEN LENGTH(icd10_codes.kode) = 3 AND EXISTS ('
        .'SELECT 1 FROM icd10_codes AS sub WHERE sub.terminologi = icd10_codes.terminologi '
        .'AND sub.versi = icd10_codes.versi AND sub.is_active = true '
        ."AND sub.kode LIKE icd10_codes.kode || '.%') THEN 1 ELSE 0 END AS punya_subkode";

    protected $fillable = [
        'kode', 'terminologi', 'versi', 'nama', 'definisi', 'sumber', 'is_active',
        'mapping_status', 'mapping_divalidasi_at', 'mapping_divalidasi_by', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'mapping_status' => StatusMapping::class,
        'mapping_divalidasi_at' => 'datetime',
        'punya_subkode' => 'boolean',
    ];

    public function scopeWithPunyaSubkode(Builder $q): Builder
    {
        return $q->select('icd10_codes.*')->selectRaw(self::SQL_PUNYA_SUBKODE);
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function validator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'mapping_divalidasi_by');
    }
}
