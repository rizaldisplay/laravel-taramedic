<?php

namespace App\Jobs;

use App\Models\OtpCode;
use App\Services\WhatsAppService;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Mengirim OTP login lewat WhatsApp di luar request login, supaya login tidak
 * ikut lambat/gagal saat gateway WhatsApp bermasalah. Payload dienkripsi karena
 * berisi OTP asli (di database OTP hanya disimpan sebagai hash).
 */
class SendWhatsAppOtp implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(
        public int $otpCodeId,
        public string $phoneNumber,
        public string $otp,
    ) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 15];
    }

    public function handle(WhatsAppService $whatsApp): void
    {
        $otpCode = OtpCode::query()->find($this->otpCodeId);

        // OTP sudah dipakai, diganti OTP baru, atau kedaluwarsa: tidak perlu dikirim.
        if ($otpCode === null || $otpCode->is_used || $otpCode->expires_at->isPast()) {
            return;
        }

        if (! $whatsApp->sendOtp($this->phoneNumber, $this->otp)) {
            throw new RuntimeException('Gateway WhatsApp gagal mengirim OTP.');
        }
    }

    public function failed(?\Throwable $exception): void
    {
        Log::error('Pengiriman OTP WhatsApp gagal setelah semua percobaan', [
            'otp_code_id' => $this->otpCodeId,
            'error' => $exception?->getMessage(),
        ]);
    }
}
