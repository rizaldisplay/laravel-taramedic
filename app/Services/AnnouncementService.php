<?php

namespace App\Services;

use App\DTOs\Queue\AnnouncementPayload;
use App\Models\AnnouncementConfig;
use App\Models\Counter;
use App\Models\QueueCall;
use App\Models\QueueTicket;
use App\Models\Visit;
use App\Models\VisitCall;

class AnnouncementService
{
    public function build(QueueTicket $ticket, Counter $counter, QueueCall $call): AnnouncementPayload
    {
        $ticket->loadMissing('service');
        $config = AnnouncementConfig::query()->first();

        $template = $config?->tts_template
            ?? config('queue_system.default_tts_template');

        $message = strtr($template, [
            '{ticket_number}' => $ticket->ticket_number,
            '{service_name}' => $ticket->service->name,
            '{counter_name}' => $counter->name,
            '{counter_code}' => $counter->code,
        ]);

        return new AnnouncementPayload(
            message: $this->dedupeWords($message),
            ticketNumber: $ticket->ticket_number,
            serviceName: $ticket->service->name,
            serviceCode: $ticket->service->code,
            counterName: $counter->name,
            counterCode: $counter->code,
            callId: $call->id,
            calledAt: $call->called_at->toIso8601String(),
            unitId: QueueDisplayConfigService::unitForPoliId($counter->poli_id),
        );
    }

    /**
     * Pengumuman pasien dipanggil ke ruang poli. Isi sama dengan panggilan
     * loket (nomor, layanan = poli, loket = ruang) tanpa data pasien.
     */
    public function buildForVisit(Visit $visit, VisitCall $call): AnnouncementPayload
    {
        $visit->loadMissing(['poli:id,name', 'ticket.service:id,code']);
        $nomor = $visit->nomorAntrean();
        $call->loadMissing('location:id,name,kode');

        $ruang = $call->location?->name ?? $visit->poli?->name ?? 'ruang poli';
        $template = config('queue_system.poli_tts_template', 'Nomor antrian {ticket_number}, silakan menuju {room_name}.');

        $message = strtr($template, [
            '{ticket_number}' => $nomor,
            '{room_name}' => $ruang,
            '{poli_name}' => (string) $visit->poli?->name,
        ]);

        return new AnnouncementPayload(
            message: $this->dedupeWords($message),
            ticketNumber: $nomor,
            serviceName: (string) $visit->poli?->name,
            serviceCode: (string) ($visit->ticket?->service?->code ?? ''),
            counterName: $ruang,
            counterCode: (string) ($call->location?->kode ?? ''),
            callId: $call->announcementCallId(),
            calledAt: $call->called_at->toIso8601String(),
            unitId: QueueDisplayConfigService::unitForPoliId($visit->poli_id),
        );
    }

    /**
     * Template "menuju loket {counter_name}" + nama "Loket 1" menghasilkan
     * "menuju loket Loket 1". Buang kata yang terulang berdampingan.
     */
    private function dedupeWords(string $message): string
    {
        return preg_replace('/\b(loket|ruang|poli)\s+(?=\1\b)/iu', '', $message) ?? $message;
    }
}
