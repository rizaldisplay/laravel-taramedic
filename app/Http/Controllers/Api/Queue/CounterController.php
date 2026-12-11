<?php

namespace App\Http\Controllers\Api\Queue;

use App\Actions\Display\GetCounterBoardData;
use App\DTOs\Queue\CalledTicketData;
use App\Enums\QueueCallQueue;
use App\Events\QueueUpdated;
use App\Exceptions\Queue\CounterServiceMismatchException;
use App\Exceptions\Queue\QueueDomainException;
use App\Http\Controllers\Controller;
use App\Models\Counter;
use App\Models\QueueTicket;
use App\Services\QueueManager;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * API "Kontroler Pemanggil" di halaman Pendaftaran Rawat Jalan.
 * {counter} = loket (tabel counters) yang dipilih petugas.
 */
class CounterController extends Controller
{
    public function __construct(
        protected QueueManager $queueManager
    ) {}

    public function dashboard(Counter $counter, GetCounterBoardData $getDashboardData): JsonResponse
    {
        return response()->json($getDashboardData->handle($counter)->toArray());
    }

    /** Panggil nomor berikutnya (atau nomor yang dipilih: body `ticket`). */
    public function callNext(Request $request, Counter $counter): JsonResponse
    {
        return $this->call($request, $counter, QueueCallQueue::Waiting);
    }

    /** Panggil dari daftar Terlewati (atau nomor yang dipilih: body `ticket`). */
    public function callNextSkip(Request $request, Counter $counter): JsonResponse
    {
        return $this->call($request, $counter, QueueCallQueue::Skip);
    }

    public function recall(Request $request, Counter $counter, QueueTicket $ticket): JsonResponse
    {
        return $this->handle(function () use ($request, $counter, $ticket) {
            $called = $this->queueManager->recall($ticket, $counter, $request->user());
            $announcement = $this->announce($called);

            return $this->ok("Pemanggilan ulang antrean {$announcement['ticket_number']} berhasil.", $announcement);
        });
    }

    /** Tombol HADIR: pasien datang, mulai dilayani. */
    public function startServing(Request $request, Counter $counter, QueueTicket $ticket): JsonResponse
    {
        return $this->handle(function () use ($request, $counter, $ticket) {
            $this->assertTicketAtCounter($ticket, $counter);
            $updated = $this->queueManager->startServing($ticket, $request->user());
            $this->broadcastUpdate();

            return $this->ok("Antrean {$updated->ticket_number} hadir dan mulai dilayani.", $this->ticketPayload($updated));
        });
    }

    /** Tombol LEWATI: kembalikan ke daftar Terlewati. */
    public function defer(Counter $counter, QueueTicket $ticket): JsonResponse
    {
        return $this->handle(function () use ($counter, $ticket) {
            $this->assertTicketAtCounter($ticket, $counter);
            $updated = $this->queueManager->defer($ticket);
            $this->broadcastUpdate();

            return $this->ok("Antrean {$updated->ticket_number} dipindah ke daftar terlewati.", $this->ticketPayload($updated));
        });
    }

    /** Tombol SELESAI: pelayanan nomor yang sedang dilayani selesai. */
    public function complete(Request $request, Counter $counter, QueueTicket $ticket): JsonResponse
    {
        return $this->handle(function () use ($request, $counter, $ticket) {
            $this->assertTicketAtCounter($ticket, $counter);
            $updated = $this->queueManager->complete($ticket, $request->user());
            $this->broadcastUpdate();

            return $this->ok("Pelayanan antrean {$updated->ticket_number} selesai.", $this->ticketPayload($updated));
        });
    }

    private function call(Request $request, Counter $counter, QueueCallQueue $queue): JsonResponse
    {
        $ticketId = $request->validate(['ticket' => ['nullable', 'integer', 'min:0']])['ticket'] ?? null;

        return $this->handle(function () use ($request, $counter, $queue, $ticketId) {
            $called = $this->queueManager->callNext(
                counter: $counter,
                operator: $request->user(),
                queue: $queue,
                ticketId: $ticketId ?: null,
            );
            $announcement = $this->announce($called);

            return $this->ok("Nomor antrean {$announcement['ticket_number']} berhasil dipanggil.", $announcement);
        });
    }

    /**
     * @param  Closure(): JsonResponse  $action
     */
    private function handle(Closure $action): JsonResponse
    {
        try {
            return $action();
        } catch (QueueDomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'error_code' => class_basename($e),
            ], 422);
        }
    }

    private function assertTicketAtCounter(QueueTicket $ticket, Counter $counter): void
    {
        if ($ticket->counter_id !== null && $ticket->counter_id !== $counter->id) {
            throw new CounterServiceMismatchException;
        }
    }

    /**
     * Suara di layar TV TIDAK disiarkan dari sini: aksi antrean memicu event
     * QueueTicketCalled, lalu listener BroadcastQueueDisplayUpdate menyiarkan
     * satu QueueDisplayUpdated dengan call_id asli. Dulu controller ini ikut
     * menyiarkan payload kedua (call_id "id-waktu") sehingga TV bersuara dua kali.
     *
     * @return array<string, mixed>
     */
    private function announce(CalledTicketData $called): array
    {
        // Papan petugas (queue-board) tetap perlu sinyal untuk memuat ulang daftar.
        $this->broadcastUpdate();

        return $called->announcement->toArray();
    }

    private function broadcastUpdate(): void
    {
        $this->broadcast(fn () => QueueUpdated::dispatch());
    }

    /**
     * Data sudah tersimpan saat broadcast dijalankan; kalau Reverb mati,
     * jangan sampai petugas melihat error lalu menekan tombol dua kali.
     */
    private function broadcast(Closure $dispatch): void
    {
        try {
            $dispatch();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function ticketPayload(QueueTicket $ticket): array
    {
        return ['id' => $ticket->id, 'ticket_number' => $ticket->ticket_number, 'status' => $ticket->status->value];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function ok(string $message, array $data): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data]);
    }
}
