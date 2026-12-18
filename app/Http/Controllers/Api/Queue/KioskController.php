<?php

namespace App\Http\Controllers\Api\Queue;

use App\Events\QueueUpdated;
use App\Exceptions\Queue\ServiceNotAvailableException;
use App\Http\Controllers\Controller;
use App\Models\Service;
use App\Services\QueueManager;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

class KioskController extends Controller
{
    /** Kode layanan antrean per penjamin; sama dengan kartu A/B/C di mesin kiosk. */
    private const SERVICE_BY_PENJAMIN = [
        'BPJS' => 'A',
        'Umum' => 'B',
        'Asuransi' => 'C',
        'Asuransi Lain' => 'C',
    ];

    public function __construct(
        private QueueManager $queue
    ) {}

    /**
     * Memproses pengambilan nomor antrean dari mesin Kiosk (Frontend React)
     */
    public function store(Request $request): JsonResponse
    {
        // 1. Validasi request dari Frontend React
        $validated = $request->validate([
            'jenisPenjamin' => 'required|string|in:'.implode(',', array_keys(self::SERVICE_BY_PENJAMIN)),
            // Opsional: mesin kiosk saat ini tidak menanyakan status pasien.
            'statusPasien' => 'nullable|string|in:Baru,Lama',
            'isPasienBaru' => 'nullable|boolean',
        ]);

        // 2. Proteksi Rate Limiting (mencegah spam klik)
        $rateLimitKey = 'kiosk-issue:'.$request->ip();

        if (RateLimiter::tooManyAttempts($rateLimitKey, 10)) {

            return response()->json([
                'success' => false,
                'message' => 'Terlalu banyak permintaan. Coba lagi sebentar.',
            ], 429);
        }

        RateLimiter::hit($rateLimitKey, 60);

        try {
            // 3. Mapping 'Jenis Penjamin' ke 'Service'
            $serviceCode = self::SERVICE_BY_PENJAMIN[$validated['jenisPenjamin']];
            // Ambil layanan yang aktif berdasarkan kode[cite: 2]
            $service = Service::query()->active()->where('code', $serviceCode)->firstOrFail();

            // 4. Generate tiket via QueueManager
            $result = $this->queue->issueFromKiosk($service);
            $ticketNumber = $result->ticket->ticket_number;

            // 5. Susun respons (sama persis dengan format Livewire sebelumnya)
            $issuedTicket = [
                'ticket_number' => $ticketNumber,
                'ticket_prefix' => $result->ticket->service->code,
                'ticket_sequence' => preg_replace('/\D+/', '', $ticketNumber) ?: $ticketNumber,
                'service_name' => $result->ticket->service->name,
                'service_code' => $result->ticket->service->code,
                'estimated_wait_minutes' => $result->estimatedWaitMinutes,
                'waiting_count' => $result->waitingCount,
                'issued_at' => $result->ticket->issued_at?->format('H:i') ?? now()->format('H:i'),
                'queue_date' => $result->ticket->queue_date?->locale('id')->translatedFormat('d M Y') ?? now()->locale('id')->translatedFormat('d M Y'),
            ];

            // Tiket sudah tersimpan: gangguan Reverb (realtime) tidak boleh
            // membuat kiosk melaporkan gagal, cukup dicatat di log.
            try {
                QueueUpdated::dispatch();
            } catch (\Throwable $broadcastError) {
                report($broadcastError);
            }

            return response()->json([
                'success' => true,
                'data' => $issuedTicket,
            ], 201);

        } catch (ServiceNotAvailableException $exception) {
            return response()->json([
                'success' => false,
                'message' => $exception->getMessage(),
            ], 400); // Bad Request[cite: 1]
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Layanan antrean belum tersedia. Hubungi petugas.',
            ], 400);
        } catch (\Throwable $e) {
            // Detail error hanya di log; endpoint ini publik (mesin kiosk).
            Log::error('Kiosk gagal menerbitkan tiket', ['exception' => $e]);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat mengambil nomor antrean. Silakan coba lagi.',
            ], 500);
        }
    }
}
