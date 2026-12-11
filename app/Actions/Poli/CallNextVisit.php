<?php

namespace App\Actions\Poli;

use App\Enums\Patient\Prioritas;
use App\Enums\Visit\VisitStatus;
use App\Exceptions\PoliServiceException;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Database\Eloquent\Builder;

/**
 * Panggil pasien menunggu berikutnya di poli: Darurat → Prioritas → Normal,
 * lalu urutan daftar. Pasien yang dilewati tidak ikut (dipanggil ulang manual).
 */
final class CallNextVisit
{
    public function __construct(private CallVisit $call) {}

    public function handle(int $poliId, User $user, ?int $dokterId = null, ?int $lokasiId = null): Visit
    {
        $next = self::queueOrder(
            Visit::query()
                ->where('poli_id', $poliId)
                ->whereDate('visit_date', now()->toDateString())
                ->where('status', VisitStatus::Terdaftar->value)
                ->when($dokterId, fn (Builder $q) => $q->where('doctor_id', $dokterId))
        )->first();

        if ($next === null) {
            throw PoliServiceException::emptyQueue();
        }

        // CallVisit mengunci baris & memeriksa ulang status (aman dari klik ganda).
        return $this->call->handle($next, $user, $lokasiId);
    }

    /** Urutan antrean poli. Isi CASE hanya literal enum (bukan input pengguna). */
    public static function queueOrder(Builder $query): Builder
    {
        return $query
            ->orderByRaw(sprintf(
                "CASE prioritas WHEN '%s' THEN 0 WHEN '%s' THEN 1 ELSE 2 END",
                Prioritas::Darurat->value,
                Prioritas::Prioritas->value,
            ))
            ->orderBy('registered_at')
            ->orderBy('id');
    }
}
