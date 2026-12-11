<?php

namespace App\Actions\Display;

use App\DTOs\Display\DisplayCounterData;
use App\Enums\QueueTicketStatus;
use App\Models\Counter;
use App\Models\QueueTicket;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Data panel "Kontroler Pemanggil" (pendaftaran rawat jalan) untuk satu loket.
 */
class GetCounterBoardData
{
    public function handle(Counter $counter): DisplayCounterData
    {
        $serviceIds = $counter->services()->pluck('services.id');

        // Nomor yang sedang dipanggil / dilayani DI LOKET INI saja.
        $currentTicket = QueueTicket::query()
            ->forToday()
            ->where('counter_id', $counter->id)
            ->whereIn('status', [QueueTicketStatus::Called, QueueTicketStatus::Serving])
            ->orderByRaw("CASE status WHEN 'called' THEN 0 ELSE 1 END")
            ->latest('called_at')
            ->first();

        $waitingTickets = $this->waiting($serviceIds)->where('skip_count', 0)->get();
        $skippedTickets = $this->waiting($serviceIds)->where('skip_count', '>', 0)->get();

        return new DisplayCounterData(
            menunggu: $waitingTickets->count(),
            terlewati: $skippedTickets->count(),
            antreanSaatIni: $currentTicket ? $this->formatTicket($currentTicket) : null,
            daftarAntrean: $waitingTickets->map(fn (QueueTicket $ticket) => $this->formatTicket($ticket))->all(),
            daftarTerlewati: $skippedTickets->map(fn (QueueTicket $ticket) => $this->formatTicket($ticket))->all(),
        );
    }

    /**
     * Tiket menunggu untuk layanan yang dilayani loket. Loket yang belum
     * dihubungkan ke layanan apa pun tetap melihat semua tiket (pemanggilan
     * akan ditolak dengan pesan yang jelas).
     *
     * @param  Collection<int, int>  $serviceIds
     * @return Builder<QueueTicket>
     */
    private function waiting(Collection $serviceIds): Builder
    {
        return QueueTicket::query()
            ->forToday()
            ->waiting()
            ->when($serviceIds->isNotEmpty(), fn (Builder $query) => $query->whereIn('service_id', $serviceIds))
            ->orderedForCall();
    }

    /**
     * Mengubah format model QueueTicket menjadi array frontend.
     *
     * @return array<string, mixed>
     */
    private function formatTicket(QueueTicket $ticket): array
    {
        return [
            'id' => (string) $ticket->id,
            'nomorAntrean' => $ticket->ticket_number,
            'nomorLoket' => $ticket->counter_id,
            'statusAntrean' => $ticket->status->label(),
            'waktuAmbil' => $ticket->issued_at?->format('H:i') ?? '-',
            'waktuPanggil' => $ticket->called_at?->format('H:i:s'),
            'estimasiTunggu' => $this->calculateWaitTime($ticket),
            'isPasienBaru' => false,
            'waitTimeColor' => 'text-green-500',
            // 0 = belum dipanggil; panggilan pertama = 1, tiap panggil ulang +1.
            'pemanggilanKe' => $ticket->status === QueueTicketStatus::Waiting ? 0 : ($ticket->recall_count + 1),
        ];
    }

    private function calculateWaitTime(QueueTicket $ticket): ?string
    {
        if ($ticket->status !== QueueTicketStatus::Waiting || ! $ticket->issued_at) {
            return null;
        }

        $minutes = (int) $ticket->issued_at->diffInMinutes(now());

        return $minutes < 1 ? '< 1 mnt' : "{$minutes} mnt";
    }
}
