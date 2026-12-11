<?php

namespace App\Actions\Poli;

use App\Enums\Appointment\AppointmentStatus;
use App\Enums\Visit\VisitStatus;
use App\Exceptions\PoliServiceException;
use App\Models\Appointment;
use App\Models\User;
use App\Models\Visit;
use App\Services\AuditLogService;
use Illuminate\Support\Facades\DB;

/**
 * Alur pelayanan poli (FHIR Encounter): Dipanggil → Dilayani (in-progress) →
 * Selesai (finished); Dilewati; Batal (cancelled, wajib alasan).
 * Selesai juga menuntaskan jadwal kunjungan terkait (arrived → fulfilled).
 */
final class UpdateVisitStatus
{
    public function handle(Visit $visit, VisitStatus $target, User $user, ?string $alasan = null): Visit
    {
        return DB::transaction(function () use ($visit, $target, $user, $alasan) {
            /** @var Visit $visit */
            $visit = Visit::query()->lockForUpdate()->findOrFail($visit->id);
            $current = $visit->statusPoli();

            if (! in_array($target, $current->next(), true)) {
                throw PoliServiceException::invalidTransition($current->label(), $target->label());
            }
            if ($target !== VisitStatus::Batal && ! $visit->visit_date->isToday()) {
                throw PoliServiceException::notToday();
            }

            $now = now();
            $visit->forceFill(array_filter([
                'status' => $target->value,
                'handled_by' => $user->id,
                'served_at' => $target === VisitStatus::Dilayani ? $now : null,
                'finished_at' => $target === VisitStatus::Selesai ? $now : null,
                'cancelled_at' => $target === VisitStatus::Batal ? $now : null,
                'alasan_batal' => $target === VisitStatus::Batal ? $alasan : null,
            ], fn ($v) => $v !== null))->save();

            if ($target === VisitStatus::Selesai) {
                Appointment::query()
                    ->where('visit_id', $visit->id)
                    ->where('status', AppointmentStatus::Arrived->value)
                    ->update(['status' => AppointmentStatus::Fulfilled->value]);
            }

            AuditLogService::record($user->id, 'poli.visit.status', 'Mengubah status pelayanan poli', null, [
                'visit_id' => $visit->id,
                'dari' => $current->value,
                'ke' => $target->value,
            ]);

            return $visit;
        });
    }
}
