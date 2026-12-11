<?php

namespace App\Actions\Display;

use App\Enums\QueueTicketStatus;
use App\Enums\Visit\VisitStatus;
use App\Models\Counter;
use App\Models\QueueCall;
use App\Models\QueueTicket;
use App\Models\VisitCall;
use App\Services\QueueDisplayConfigService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Keadaan layar monitor antrean (/kiosq-antrian) untuk satu unit, supaya layar
 * yang baru dibuka / di-refresh langsung menampilkan panggilan terakhir dan
 * antrean berikutnya, bukan "---".
 *
 * Endpoint publik: hanya nomor tiket, layanan, dan loket. Tanpa data pasien.
 */
class GetUnitDisplayBoard
{
    private const NEXT_LIMIT = 3;

    /**
     * @param  int|null  $poliId  null = semua unit
     * @return array<string, mixed>
     */
    public function handle(?int $poliId): array
    {
        $counterIds = $poliId === null
            ? null
            : Counter::query()->where('poli_id', $poliId)->pluck('id');

        return [
            'current' => $this->latest($this->currentCall($counterIds), $this->currentPoliCall($poliId)),
            'next_queues' => $this->nextQueues($counterIds),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Panggilan terakhir hari ini di loket unit ini. Nomor yang sudah selesai
     * tetap tampil (layar tidak kosong); nomor yang dilewati (kembali menunggu)
     * tidak ditampilkan.
     *
     * @param  Collection<int, int>|null  $counterIds
     * @return array<string, mixed>|null
     */
    private function currentCall(?Collection $counterIds): ?array
    {
        if ($counterIds !== null && $counterIds->isEmpty()) {
            return null;
        }

        $call = QueueCall::query()
            ->when($counterIds !== null, fn (Builder $q) => $q->whereIn('counter_id', $counterIds))
            ->whereHas('queueTicket', fn (Builder $q) => $q->forToday()->where('status', '!=', QueueTicketStatus::Waiting))
            ->with(['queueTicket.service:id,name,code', 'counter:id,name,code,poli_id'])
            ->latest('id')
            ->first();

        if ($call === null) {
            return null;
        }

        $ticket = $call->queueTicket;

        return [
            'call_id' => $call->id,
            'ticket_number' => $ticket->ticket_number,
            'service_name' => $ticket->service?->name,
            'service_code' => $ticket->service?->code,
            'counter_name' => $call->counter?->name,
            'counter_code' => $call->counter?->code,
            'status' => $ticket->status->value,
            'called_at' => $call->called_at?->toIso8601String(),
            'unit_id' => QueueDisplayConfigService::unitForPoliId($call->counter?->poli_id),
        ];
    }

    /**
     * Panggilan terakhir pasien ke ruang poli hari ini (poli unit ini, atau
     * semua poli). Kunjungan yang dibatalkan/dilewati tidak ditampilkan.
     *
     * @return array<string, mixed>|null
     */
    private function currentPoliCall(?int $poliId): ?array
    {
        $call = VisitCall::query()
            ->when($poliId !== null, fn (Builder $q) => $q->where('poli_id', $poliId))
            ->whereDate('called_at', now()->toDateString())
            ->whereHas('visit', fn (Builder $q) => $q->whereNotIn('status', [VisitStatus::Batal->value, VisitStatus::Dilewati->value]))
            ->with(['visit:id,nomor_kunjungan,ticket_id,poli_id,status', 'visit.poli:id,name', 'visit.ticket.service:id,code', 'location:id,name,kode'])
            ->latest('id')
            ->first();

        if ($call === null) {
            return null;
        }

        return [
            'call_id' => $call->announcementCallId(),
            'ticket_number' => $call->visit->nomorAntrean(),
            'service_name' => $call->visit->poli?->name,
            'service_code' => $call->visit->ticket?->service?->code,
            'counter_name' => $call->location?->name ?? $call->visit->poli?->name,
            'counter_code' => $call->location?->kode,
            'status' => $call->visit->status,
            'called_at' => $call->called_at?->toIso8601String(),
            'unit_id' => QueueDisplayConfigService::unitForPoliId($call->poli_id),
        ];
    }

    /**
     * Yang paling baru dipanggil di antara panggilan loket dan panggilan poli.
     *
     * @param  array<string, mixed>|null  $a
     * @param  array<string, mixed>|null  $b
     * @return array<string, mixed>|null
     */
    private function latest(?array $a, ?array $b): ?array
    {
        if ($a === null || $b === null) {
            return $a ?? $b;
        }

        return strcmp((string) $b['called_at'], (string) $a['called_at']) > 0 ? $b : $a;
    }

    /**
     * Nomor menunggu berikutnya untuk layanan yang dilayani loket unit ini.
     *
     * @param  Collection<int, int>|null  $counterIds
     * @return list<string>
     */
    private function nextQueues(?Collection $counterIds): array
    {
        $query = QueueTicket::query()->forToday()->waiting()->orderedForCall()->limit(self::NEXT_LIMIT);

        if ($counterIds !== null) {
            if ($counterIds->isEmpty()) {
                return [];
            }

            $query->whereIn('service_id', function ($sub) use ($counterIds): void {
                $sub->select('service_id')->from('counter_service')->whereIn('counter_id', $counterIds);
            });
        }

        return $query->pluck('ticket_number')->all();
    }
}
