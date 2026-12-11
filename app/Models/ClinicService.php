<?php

namespace App\Models;

use App\Enums\Tarif\Penjamin;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Master layanan operasional klinik (bukan `Service` antrean). */
class ClinicService extends Model
{
    /** Literal (tanpa input pengguna): tarif umum berlaku, untuk pengurutan. */
    private const SQL_TARIF_UMUM = '(SELECT t.nominal FROM clinic_service_tariffs AS t WHERE t.clinic_service_id = clinic_services.id '
        ."AND t.penjamin = 'umum' AND t.berlaku_sampai IS NULL) AS tarif_umum_urut";

    protected $fillable = ['kode', 'nama', 'deskripsi', 'is_active', 'created_by', 'updated_by'];

    protected $casts = ['is_active' => 'boolean'];

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function tarif(): HasMany
    {
        return $this->hasMany(ClinicServiceTariff::class);
    }

    public function tarifAktif(): HasMany
    {
        return $this->hasMany(ClinicServiceTariff::class)->whereNull('berlaku_sampai');
    }

    public function riwayat(): HasMany
    {
        return $this->hasMany(ClinicServiceHistory::class)->latest('id');
    }

    public function tarifBerlaku(Penjamin $penjamin): ?ClinicServiceTariff
    {
        return $this->tarifAktif->first(fn (ClinicServiceTariff $t) => $t->penjamin === $penjamin);
    }

    public function scopeWithTarifUmum(Builder $q): Builder
    {
        return $q->select('clinic_services.*')->selectRaw(self::SQL_TARIF_UMUM);
    }
}
