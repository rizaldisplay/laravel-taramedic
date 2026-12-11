<?php

namespace App\Models;

use App\Enums\Tarif\Penjamin;
use App\Enums\Tindakan\KategoriTindakan;
use App\Enums\Tindakan\StatusMappingTindakan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Master tindakan (SATUSEHAT Procedure). Tarif di procedure_tariffs, riwayat di procedure_histories. */
class Procedure extends Model
{
    /** Literal (tanpa input pengguna): tarif umum yang berlaku, untuk pengurutan. */
    private const SQL_TARIF_UMUM = '(SELECT t.nominal FROM procedure_tariffs AS t WHERE t.procedure_id = procedures.id '
        ."AND t.penjamin = 'umum' AND t.berlaku_sampai IS NULL) AS tarif_umum_urut";

    protected $fillable = [
        'kode', 'nama', 'kategori', 'ringkasan', 'poli_id', 'profesi', 'icd9cm_code', 'icd9cm_versi',
        'icd9cm_display', 'kptl_code', 'snomed_code', 'snomed_display', 'mapping_status', 'billable',
        'butuh_bmhp', 'sumber', 'is_active', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'kategori' => KategoriTindakan::class,
        'mapping_status' => StatusMappingTindakan::class,
        'profesi' => 'array',
        'billable' => 'boolean',
        'butuh_bmhp' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function poli(): BelongsTo
    {
        return $this->belongsTo(Poli::class);
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function tarif(): HasMany
    {
        return $this->hasMany(ProcedureTariff::class);
    }

    /** Tarif yang berlaku saat ini (satu per penjamin). */
    public function tarifAktif(): HasMany
    {
        return $this->hasMany(ProcedureTariff::class)->whereNull('berlaku_sampai');
    }

    public function riwayat(): HasMany
    {
        return $this->hasMany(ProcedureHistory::class)->latest('id');
    }

    public function tarifBerlaku(Penjamin $penjamin): ?ProcedureTariff
    {
        return $this->tarifAktif->first(fn (ProcedureTariff $t) => $t->penjamin === $penjamin);
    }

    public function scopeWithTarifUmum(Builder $q): Builder
    {
        return $q->select('procedures.*')->selectRaw(self::SQL_TARIF_UMUM);
    }
}
