<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** Error domain jadwal kunjungan: dirender sebagai 422 dengan pesan pada kolom terkait. */
class AppointmentException extends RuntimeException
{
    public function __construct(string $message, private readonly string $field = 'jamMulai')
    {
        parent::__construct($message);
    }

    public static function slotTaken(): self
    {
        return new self('Slot ini sudah tidak tersedia. Pilih slot lain.');
    }

    public static function walkInOnly(string $poli): self
    {
        return new self("{$poli} hanya melayani pasien walk-in. Ubah mode layanan di Organisasi > Unit & Poli untuk menerima jadwal.", 'poliId');
    }

    public static function duplicate(): self
    {
        return new self('Pasien sudah memiliki jadwal di poli ini pada tanggal tersebut.', 'tanggal');
    }

    public static function notCancellable(): self
    {
        return new self('Hanya jadwal berstatus Terjadwal yang dapat dibatalkan.', 'status');
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $this->getMessage(),
            'error_code' => 'APPOINTMENT_INVALID',
            'errors' => [$this->field => [$this->getMessage()]],
        ], 422);
    }
}
