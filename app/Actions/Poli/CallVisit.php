<?php

namespace App\Actions\Poli;

use App\Enums\Visit\VisitStatus;
use App\Events\VisitCalled;
use App\Exceptions\PoliServiceException;
use App\Models\ServiceLocation;
use App\Models\User;
use App\Models\Visit;
use App\Models\VisitCall;
use App\Services\AnnouncementService;
use App\Services\AuditLogService;
use Illuminate\Support\Facades\DB;

/**
 * Panggil pasien ke ruang poli (pertama kali, ulang, atau setelah dilewati).
 * Satu dokter di satu poli hanya boleh punya satu pasien berstatus Dipanggil.
 */
final class CallVisit
{
    public function __construct(
        private AnnouncementService $announcements,
    ) {}

    public function handle(Visit $visit, User $user, ?int $lokasiId = null): Visit
    {
        [$visit, $call] = DB::transaction(function () use ($visit, $user, $lokasiId) {
            /** @var Visit $visit */
            $visit = Visit::query()->lockForUpdate()->findOrFail($visit->id);
            $status = $visit->statusPoli();

            if (! $visit->visit_date->isToday()) {
                throw PoliServiceException::notToday();
            }
            if (! $status->callable()) {
                throw PoliServiceException::notCallable($status->label());
            }

            $lain = Visit::query()
                ->where('poli_id', $visit->poli_id)
                ->where('doctor_id', $visit->doctor_id)
                ->whereDate('visit_date', $visit->visit_date)
                ->where('status', VisitStatus::Dipanggil->value)
                ->whereKeyNot($visit->id)
                ->lockForUpdate()
                ->first();
            if ($lain !== null) {
                throw PoliServiceException::stillCalled($lain->nomorAntrean());
            }

            $lokasiId ??= $visit->service_location_id;
            $lokasiValid = ServiceLocation::query()->whereKey($lokasiId)
                ->where(fn ($q) => $q->where('poli_id', $visit->poli_id)->orWhere('id', $visit->service_location_id))
                ->exists();
            if (! $lokasiValid) {
                throw PoliServiceException::invalidLocation();
            }

            $now = now();
            $visit->forceFill([
                'status' => VisitStatus::Dipanggil->value,
                'call_count' => $visit->call_count + 1,
                'called_at' => $now,
                'service_location_id' => $lokasiId,
                'handled_by' => $user->id,
            ])->save();

            $call = VisitCall::query()->create([
                'visit_id' => $visit->id,
                'poli_id' => $visit->poli_id,
                'service_location_id' => $lokasiId,
                'user_id' => $user->id,
                'called_at' => $now,
            ]);

            AuditLogService::record($user->id, 'poli.visit.called', 'Memanggil pasien ke ruang poli', null, [
                'visit_id' => $visit->id,
                'visit_call_id' => $call->id,
                'panggilan_ke' => $visit->call_count,
            ]);

            return [$visit, $call];
        });

        // Setelah commit: siaran gagal tidak membatalkan panggilan (listener menangkap error).
        VisitCalled::dispatch($visit, $call, $this->announcements->buildForVisit($visit, $call));

        return $visit;
    }
}
