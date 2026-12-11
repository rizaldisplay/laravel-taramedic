<?php

namespace App\Http\Controllers\Api\Registrasi;

use App\Actions\Referral\CreateReferral;
use App\Actions\Referral\UpdateReferralStatus;
use App\Enums\Referral\ReferralDirection;
use App\Enums\Referral\ReferralPriority;
use App\Enums\Referral\ReferralStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Referral\StoreReferralRequest;
use App\Http\Resources\ReferralResource;
use App\Models\Doctor;
use App\Models\Poli;
use App\Models\Referral;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Rujukan pasien masuk/keluar (FHIR ServiceRequest). */
class ReferralController extends Controller
{
    private const RELASI = ['patient', 'poli', 'doctor.healthWorker', 'visit', 'asal', 'creator'];

    /** GET /referrals/options */
    public function options(): JsonResponse
    {
        Gate::authorize('viewAny', Referral::class);

        return response()->json([
            'poli' => Poli::query()->where('is_active', true)->orderBy('name')->get()
                ->map(fn (Poli $p) => ['id' => $p->id, 'nama' => $p->name])->all(),
            'dokter' => Doctor::query()->available()->with('healthWorker')->get()
                ->sortBy(fn (Doctor $d) => $d->displayName())
                ->map(fn (Doctor $d) => ['id' => $d->id, 'nama' => $d->displayName(), 'poliId' => $d->poli_id])
                ->values()->all(),
            'prioritas' => array_map(fn (ReferralPriority $p) => ['value' => $p->value, 'label' => $p->label()], ReferralPriority::cases()),
            'status' => array_map(fn (ReferralStatus $s) => ['value' => $s->value, 'label' => $s->label()], ReferralStatus::cases()),
        ]);
    }

    /** GET /referrals?tab=masuk|keluar|riwayat&status=&q=&dari=&sampai=&page=&perPage= */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Referral::class);

        $v = $request->validate([
            'tab' => ['nullable', Rule::in(['masuk', 'keluar', 'riwayat'])],
            'status' => ['nullable', Rule::enum(ReferralStatus::class)],
            'q' => ['nullable', 'string', 'max:100'],
            'dari' => ['nullable', 'date_format:Y-m-d'],
            'sampai' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:dari'],
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'in:10,25,50'],
        ]);
        $tab = $v['tab'] ?? 'masuk';

        $query = Referral::query()->with(self::RELASI)
            ->when($tab === 'riwayat',
                fn (Builder $q) => $q->whereIn('status', ReferralStatus::riwayat()),
                fn (Builder $q) => $q->where('arah', $tab)->whereNotIn('status', ReferralStatus::riwayat()))
            ->when($v['status'] ?? null, fn (Builder $q, string $s) => $q->where('status', $s))
            ->when($v['dari'] ?? null, fn (Builder $q, string $d) => $q->whereDate('tanggal_rujukan', '>=', $d))
            ->when($v['sampai'] ?? null, fn (Builder $q, string $d) => $q->whereDate('tanggal_rujukan', '<=', $d))
            ->when(isset($v['q']) ? trim($v['q']) : null, function (Builder $q, string $term) {
                $like = '%'.mb_strtolower($term).'%';
                $q->where(fn (Builder $w) => $w
                    ->whereRaw('LOWER(nomor) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(faskes_nama) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(diagnosis_kode, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(diagnosis_nama, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(nomor_surat_asal, \'\')) LIKE ?', [$like])
                    ->orWhereHas('patient', fn (Builder $p) => $p
                        ->whereRaw('LOWER(nama_lengkap) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(nomor_rm) LIKE ?', [$like])));
            })
            ->orderByDesc('tanggal_rujukan')->orderByDesc('id');

        $page = $query->paginate((int) ($v['perPage'] ?? 10), ['*'], 'page', (int) ($v['page'] ?? 1));

        return response()->json([
            'data' => ReferralResource::collection($page->items()),
            'meta' => [
                'currentPage' => $page->currentPage(),
                'perPage' => $page->perPage(),
                'totalData' => $page->total(),
                'lastPage' => max(1, $page->lastPage()),
            ],
            'ringkasan' => [
                'masuk' => Referral::query()->where('arah', ReferralDirection::Masuk->value)->whereNotIn('status', ReferralStatus::riwayat())->count(),
                'keluar' => Referral::query()->where('arah', ReferralDirection::Keluar->value)->whereNotIn('status', ReferralStatus::riwayat())->count(),
                'riwayat' => Referral::query()->whereIn('status', ReferralStatus::riwayat())->count(),
                'rujukanBalik' => Referral::query()->whereNotNull('rujukan_asal_id')->count(),
            ],
        ]);
    }

    /** GET /referrals/{referral} */
    public function show(Referral $referral): ReferralResource
    {
        Gate::authorize('view', $referral);

        return new ReferralResource($referral->load([...self::RELASI, 'balasan']));
    }

    /** POST /referrals */
    public function store(StoreReferralRequest $request, CreateReferral $create): JsonResponse
    {
        $referral = $create->execute($request->attrs(), $request->user()?->id);

        return (new ReferralResource($referral->load([...self::RELASI, 'balasan'])))->response()->setStatusCode(201);
    }

    /** PATCH /referrals/{referral}/status { status, alasan? } */
    public function updateStatus(Request $request, Referral $referral, UpdateReferralStatus $update): ReferralResource
    {
        Gate::authorize('updateStatus', $referral);

        $v = $request->validate([
            'status' => ['required', Rule::enum(ReferralStatus::class)],
            'alasan' => ['nullable', 'string', 'max:255'],
        ]);

        $alasan = isset($v['alasan']) ? trim($v['alasan']) ?: null : null;
        $updated = $update->execute($referral, ReferralStatus::from($v['status']), $alasan, $request->user()?->id);

        return new ReferralResource($updated->load([...self::RELASI, 'balasan']));
    }
}
