<?php

namespace App\Http\Controllers\Api\Pelayanan;

use App\Actions\Poli\CallNextVisit;
use App\Actions\Poli\CallVisit;
use App\Actions\Poli\UpdateVisitStatus;
use App\Enums\Visit\VisitStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Poli\PoliVisitResource;
use App\Models\Doctor;
use App\Models\Poli;
use App\Models\QueueTicket;
use App\Models\ServiceLocation;
use App\Models\Visit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Poli Rawat Jalan: worklist kunjungan per poli, panggil pasien ke ruang
 * (diumumkan di layar TV unit), dan alur status pelayanan (FHIR Encounter).
 */
class PoliRawatJalanController extends Controller
{
    private const MAX_ROWS = 500;

    /** Poli aktif beserta ruang & dokter yang tersedia hari ini. */
    public function options(): JsonResponse
    {
        Gate::authorize('viewAny', Visit::class);

        $polis = Poli::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']);
        $lokasi = ServiceLocation::query()->where('is_active', true)->whereNotNull('poli_id')
            ->orderBy('name')->get(['id', 'name', 'poli_id'])->groupBy('poli_id');
        $dokter = Doctor::query()->available()->with('healthWorker')->orderBy('name')->get()->groupBy('poli_id');

        return response()->json(['data' => $polis->map(fn (Poli $p) => [
            'id' => $p->id,
            'nama' => $p->name,
            'unitLayar' => 'poli-'.$p->id,
            'ruang' => ($lokasi[$p->id] ?? collect())->map(fn (ServiceLocation $l) => ['id' => $l->id, 'nama' => $l->name])->values(),
            'dokter' => ($dokter[$p->id] ?? collect())->map(fn (Doctor $d) => ['id' => $d->id, 'nama' => $d->displayName()])->values(),
        ])->values()]);
    }

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Visit::class);

        $v = $request->validate([
            'poliId' => ['required', 'integer', Rule::exists('polis', 'id')],
            'tanggal' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today', 'after_or_equal:'.now()->subDays(31)->toDateString()],
            'dokterId' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in([...array_column(VisitStatus::cases(), 'value'), 'antre'])],
            'q' => ['nullable', 'string', 'max:50'],
        ]);
        $tanggal = $v['tanggal'] ?? now()->toDateString();

        $base = Visit::query()
            ->where('poli_id', $v['poliId'])
            ->whereDate('visit_date', $tanggal)
            ->when($v['dokterId'] ?? null, fn (Builder $q, $id) => $q->where('doctor_id', $id));

        $ringkasan = (clone $base)->selectRaw('status, count(*) as jumlah')->groupBy('status')->pluck('jumlah', 'status');
        $hitung = fn (VisitStatus $s) => (int) ($ringkasan[$s->value] ?? 0);

        $rows = CallNextVisit::queueOrder(
            (clone $base)
                ->with(['patient:id,nama_lengkap,nomor_rm,jenis_kelamin,tanggal_lahir', 'poli:id,name', 'doctor.healthWorker', 'location:id,name', 'appointment', 'ticket:id,ticket_number'])
                ->when($v['status'] ?? null, fn (Builder $q, $s) => $s === 'antre'
                    ? $q->whereIn('status', VisitStatus::antre())
                    : $q->where('status', $s))
                ->when(trim((string) ($v['q'] ?? '')) !== '', function (Builder $q) use ($v, $tanggal) {
                    $like = '%'.addcslashes(trim($v['q']), '%_\\').'%';
                    // ticket_id berupa string: cari id tiket dulu, bukan whereHas (bigint = varchar).
                    $tiket = QueueTicket::query()->whereDate('queue_date', $tanggal)->where('ticket_number', 'like', $like)
                        ->limit(self::MAX_ROWS)->pluck('id')->map(fn ($id) => (string) $id)->all();
                    $q->where(fn (Builder $w) => $w
                        ->whereIn('ticket_id', $tiket)
                        ->orWhere('nomor_kunjungan', 'like', $like)
                        ->orWhereHas('patient', fn (Builder $p) => $p->where('nama_lengkap', 'like', $like)->orWhere('nomor_rm', 'like', $like)));
                })
        )->limit(self::MAX_ROWS)->get();

        return response()->json([
            'data' => PoliVisitResource::collection($rows)->resolve(),
            'tanggal' => $tanggal,
            'ringkasan' => [
                'total' => (int) $ringkasan->sum(),
                'menunggu' => $hitung(VisitStatus::Terdaftar),
                'dipanggil' => $hitung(VisitStatus::Dipanggil),
                'dilewati' => $hitung(VisitStatus::Dilewati),
                'dilayani' => $hitung(VisitStatus::Dilayani),
                'selesai' => $hitung(VisitStatus::Selesai),
                'batal' => $hitung(VisitStatus::Batal),
                // Rata-rata menit tunggu (daftar → mulai dilayani) hari itu.
                'rataTunggu' => $this->rataTunggu(clone $base),
            ],
        ]);
    }

    public function callNext(Request $request, CallNextVisit $action): JsonResponse
    {
        Gate::authorize('serve', Visit::class);

        $v = $request->validate([
            'poliId' => ['required', 'integer', Rule::exists('polis', 'id')],
            'dokterId' => ['nullable', 'integer', Rule::exists('doctors', 'id')],
            'lokasiId' => ['nullable', 'integer', Rule::exists('service_locations', 'id')],
        ]);

        $visit = $action->handle($v['poliId'], $request->user(), $v['dokterId'] ?? null, $v['lokasiId'] ?? null);

        return $this->respond($visit, 'Pasien '.$visit->nomorAntrean().' dipanggil.');
    }

    public function call(Request $request, Visit $visit, CallVisit $action): JsonResponse
    {
        Gate::authorize('serve', $visit);

        $v = $request->validate(['lokasiId' => ['nullable', 'integer', Rule::exists('service_locations', 'id')]]);
        $visit = $action->handle($visit, $request->user(), $v['lokasiId'] ?? null);

        return $this->respond($visit, 'Pasien '.$visit->nomorAntrean().' dipanggil.');
    }

    public function updateStatus(Request $request, Visit $visit, UpdateVisitStatus $action): JsonResponse
    {
        Gate::authorize('serve', $visit);

        $v = $request->validate([
            'status' => ['required', Rule::in([VisitStatus::Dilayani->value, VisitStatus::Dilewati->value, VisitStatus::Selesai->value, VisitStatus::Batal->value])],
            'alasan' => ['nullable', 'string', 'max:255', Rule::requiredIf($request->input('status') === VisitStatus::Batal->value), 'min:3'],
        ], ['alasan.required' => 'Alasan pembatalan wajib diisi.']);

        $visit = $action->handle($visit, VisitStatus::from($v['status']), $request->user(), $v['alasan'] ?? null);

        return $this->respond($visit, 'Status '.$visit->statusPoli()->label().'.');
    }

    private function respond(Visit $visit, string $message): JsonResponse
    {
        $visit->load(['patient:id,nama_lengkap,nomor_rm,jenis_kelamin,tanggal_lahir', 'poli:id,name', 'doctor.healthWorker', 'location:id,name', 'appointment', 'ticket:id,ticket_number']);

        return response()->json(['message' => $message, 'data' => (new PoliVisitResource($visit))->resolve()]);
    }

    private function rataTunggu(Builder $query): ?int
    {
        $rows = $query->whereNotNull('served_at')->get(['registered_at', 'served_at']);

        return $rows->isEmpty() ? null
            : (int) round($rows->avg(fn (Visit $v) => $v->registered_at->diffInMinutes($v->served_at)));
    }
}
