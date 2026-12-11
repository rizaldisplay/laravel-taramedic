<?php

namespace App\Events;

use App\DTOs\Queue\AnnouncementPayload;
use App\Models\Visit;
use App\Models\VisitCall;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Pasien dipanggil ke ruang poli. Disiarkan ke layar TV oleh listener
 * BroadcastQueueDisplayUpdate (payload hanya nomor antrean, poli, ruang).
 */
class VisitCalled
{
    use Dispatchable;

    public function __construct(
        public Visit $visit,
        public VisitCall $call,
        public AnnouncementPayload $announcement,
    ) {}
}
