<?php

namespace App\Actions\Approval;

use App\Enums\Approval\JenisDokumen;
use App\Exceptions\ApprovalException;
use App\Models\ApprovalFlow;

/**
 * Satu jenis dokumen hanya boleh dilayani satu alur aktif, supaya pengajuan
 * selalu punya rute yang pasti. Dipanggil di dalam transaksi (mengunci alur aktif).
 */
final class EnsureNoFlowConflict
{
    /** @param list<string> $jenisDokumen jenis dokumen versi terbit alur yang akan aktif */
    public function check(ApprovalFlow $flow, array $jenisDokumen): void
    {
        $others = ApprovalFlow::query()->where('aktif', true)->whereKeyNot($flow->id)
            ->lockForUpdate()->with('publishedVersion')->get();

        foreach ($others as $other) {
            $overlap = array_values(array_intersect($jenisDokumen, $other->publishedVersion?->jenis_dokumen ?? []));
            if ($overlap !== []) {
                throw ApprovalException::flowConflict(
                    array_map(fn (string $j) => JenisDokumen::from($j)->label(), $overlap),
                    $other->nama,
                );
            }
        }
    }
}
