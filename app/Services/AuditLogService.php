<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class AuditLogService
{
    /**
     * Catat satu jejak audit ke tabel `audit_logs`.
     *
     * $subject = data yang disentuh (mis. Patient, Visit); disimpan sebagai subject_type + subject_id
     * agar riwayat satu data bisa dicari lewat AuditLog::untuk($model).
     */
    public static function record(
        ?int $userId,
        string $action,
        string $description,
        ?Request $request = null,
        ?array $payload = null,
        ?Model $subject = null,
    ): AuditLog {
        $request = $request ?? request();

        return AuditLog::create([
            'user_id'      => $userId,
            'action'       => $action,
            'description'  => mb_substr($description, 0, 255),
            'subject_type' => $subject?->getMorphClass(),
            'subject_id'   => $subject?->getKey(),
            'ip_address'   => $request?->ip(),
            'user_agent'   => $request?->userAgent(),
            'payload'      => $payload,
        ]);
    }
}
