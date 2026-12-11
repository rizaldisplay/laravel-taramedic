<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** Aturan Pusat Persetujuan dilanggar (422 per field, atau 403 bila bukan haknya). */
class ApprovalException extends RuntimeException
{
    public function __construct(string $message, private readonly string $field = 'status', private readonly int $status = 422)
    {
        parent::__construct($message);
    }

    public static function noActiveFlow(string $jenis): self
    {
        return new self("Belum ada alur persetujuan aktif untuk {$jenis}. Hubungi admin untuk menerbitkan alur.", 'jenisDokumen');
    }

    public static function notPending(string $label): self
    {
        return new self("Pengajuan berstatus {$label} tidak dapat diputuskan.");
    }

    public static function selfDecision(): self
    {
        return new self('Pengaju tidak dapat memutuskan pengajuannya sendiri.', 'status', 403);
    }

    public static function notYourTurn(): self
    {
        return new self('Anda bukan penyetuju pada tahap yang sedang berjalan.', 'status', 403);
    }

    public static function returnNotAllowed(string $jenis): self
    {
        return new self("{$jenis} hanya dapat disetujui atau ditolak.", 'keputusan');
    }

    public static function notOwner(): self
    {
        return new self('Hanya pengaju yang dapat melakukan tindakan ini.', 'status', 403);
    }

    public static function cannotCancel(string $label): self
    {
        return new self("Pengajuan berstatus {$label} tidak dapat ditarik.");
    }

    public static function cannotResubmit(string $label): self
    {
        return new self("Hanya pengajuan yang dikembalikan yang dapat diajukan ulang (status saat ini: {$label}).");
    }

    /** @param list<string> $jenis */
    public static function flowConflict(array $jenis, string $namaAlur): self
    {
        return new self('Jenis dokumen '.implode(', ', $jenis)." sudah memakai alur aktif \"{$namaAlur}\". Nonaktifkan alur itu atau hapus jenis dokumennya.", 'jenisDokumen');
    }

    public static function neverPublished(): self
    {
        return new self('Alur yang belum pernah diterbitkan tidak dapat diaktifkan.', 'aktif');
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $this->getMessage(),
            'error_code' => $this->status === 403 ? 'APPROVAL_FORBIDDEN' : 'APPROVAL_INVALID',
            'errors' => [$this->field => [$this->getMessage()]],
        ], $this->status);
    }
}
