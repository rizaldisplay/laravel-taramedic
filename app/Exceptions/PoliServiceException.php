<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** Aturan pelayanan poli dilanggar (422 dengan error per field). */
class PoliServiceException extends RuntimeException
{
    public function __construct(string $message, private readonly string $field = 'status')
    {
        parent::__construct($message);
    }

    public static function notToday(): self
    {
        return new self('Hanya kunjungan hari ini yang dapat dilayani.');
    }

    public static function notCallable(string $label): self
    {
        return new self("Pasien berstatus {$label} tidak dapat dipanggil.");
    }

    public static function stillCalled(string $nomor): self
    {
        return new self("Pasien {$nomor} masih berstatus Dipanggil. Tandai Mulai Layani atau Lewati terlebih dahulu.");
    }

    public static function emptyQueue(): self
    {
        return new self('Tidak ada pasien menunggu di poli ini.');
    }

    public static function invalidLocation(): self
    {
        return new self('Ruang tidak sesuai dengan poli kunjungan.', 'lokasiId');
    }

    public static function invalidTransition(string $from, string $to): self
    {
        return new self("Status {$from} tidak dapat diubah menjadi {$to}.");
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $this->getMessage(),
            'error_code' => 'POLI_SERVICE_INVALID',
            'errors' => [$this->field => [$this->getMessage()]],
        ], 422);
    }
}
