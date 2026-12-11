<?php

namespace App\Http\Controllers\Api\Persetujuan;

use App\Actions\Approval\CancelApprovalRequest;
use App\Actions\Approval\DecideApprovalRequest;
use App\Actions\Approval\ResubmitApprovalRequest;
use App\Enums\Approval\ApprovalStatus;
use App\Enums\Approval\Keputusan;
use App\Enums\Approval\LogAksi;
use App\Http\Controllers\Controller;
use App\Http\Resources\Approval\ApprovalRequestDetailResource;
use App\Http\Resources\Approval\ApprovalRequestResource;
use App\Models\ApprovalRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Kotak Persetujuan: tugas yang menunggu keputusan pengguna, pengajuan
 * miliknya, dan riwayat keputusannya.
 */
class KotakPersetujuanController extends Controller
{
    private const TABS = ['kotak_masuk', 'pengajuan_saya', 'riwayat'];

    private const MAX_ROWS = 200;

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', ApprovalRequest::class);

        $v = $request->validate([
            'tab' => ['nullable', Rule::in(self::TABS)],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $user = $request->user();
        $tab = $v['tab'] ?? 'kotak_masuk';

        $rows = $this->tab($tab, $user)
            ->with(['pengaju:id,name', 'steps:id,approval_request_id,urutan,nama_tahap,status'])
            ->when(trim((string) ($v['q'] ?? '')) !== '', function (Builder $q) use ($v) {
                $like = '%'.addcslashes(mb_strtolower(trim($v['q'])), '%_\\').'%';
                $q->where(fn (Builder $w) => $w
                    ->whereRaw('lower(nomor) like ?', [$like])
                    ->orWhereRaw('lower(nomor_dokumen) like ?', [$like])
                    ->orWhereRaw('lower(judul) like ?', [$like])
                    ->orWhereHas('pengaju', fn (Builder $p) => $p->whereRaw('lower(name) like ?', [$like])));
            })
            ->limit(self::MAX_ROWS)
            ->get();

        return response()->json([
            'data' => ApprovalRequestResource::collection($rows)->resolve(),
            'jumlah' => [
                'kotak_masuk' => $this->tab('kotak_masuk', $user)->count(),
                // Pengajuan yang masih berjalan (menunggu atau perlu revisi).
                'pengajuan_saya' => $this->tab('pengajuan_saya', $user)
                    ->whereIn('status', [ApprovalStatus::Menunggu->value, ApprovalStatus::Dikembalikan->value])->count(),
                'riwayat' => $this->tab('riwayat', $user)->count(),
            ],
        ]);
    }

    public function show(Request $request, ApprovalRequest $approval): JsonResponse
    {
        Gate::authorize('view', $approval);

        return $this->detail($approval);
    }

    public function decide(Request $request, ApprovalRequest $approval, DecideApprovalRequest $action): JsonResponse
    {
        Gate::authorize('view', $approval);

        $keputusan = Keputusan::tryFrom((string) $request->input('keputusan'));
        $v = $request->validate([
            'keputusan' => ['required', Rule::enum(Keputusan::class)],
            'catatan' => ['nullable', 'string', 'max:500', Rule::requiredIf($keputusan?->wajibCatatan() ?? false), 'min:3'],
        ], ['catatan.required' => 'Catatan wajib diisi untuk menolak atau mengembalikan pengajuan.']);

        $approval = $action->handle($approval, $request->user(), Keputusan::from($v['keputusan']), $this->catatan($v));

        return $this->detail($approval, 'Keputusan '.mb_strtolower(Keputusan::from($v['keputusan'])->label()).' tersimpan.');
    }

    public function cancel(Request $request, ApprovalRequest $approval, CancelApprovalRequest $action): JsonResponse
    {
        Gate::authorize('view', $approval);
        $v = $request->validate(['catatan' => ['nullable', 'string', 'max:500']]);

        return $this->detail($action->handle($approval, $request->user(), $this->catatan($v)), 'Pengajuan ditarik.');
    }

    public function resubmit(Request $request, ApprovalRequest $approval, ResubmitApprovalRequest $action): JsonResponse
    {
        Gate::authorize('view', $approval);
        $v = $request->validate(['catatan' => ['nullable', 'string', 'max:500']]);

        return $this->detail($action->handle($approval, $request->user(), $this->catatan($v)), 'Pengajuan diajukan ulang.');
    }

    private function tab(string $tab, User $user): Builder
    {
        return match ($tab) {
            'kotak_masuk' => ApprovalRequest::query()->awaiting($user)->orderBy('submitted_at')->orderBy('id'),
            'pengajuan_saya' => ApprovalRequest::query()->where('pengaju_id', $user->id)->latest('updated_at')->orderByDesc('id'),
            'riwayat' => ApprovalRequest::query()
                ->whereExists(fn (QueryBuilder $l) => $l->selectRaw('1')->from('approval_request_logs')
                    ->whereColumn('approval_request_logs.approval_request_id', 'approval_requests.id')
                    ->where('approval_request_logs.user_id', $user->id)
                    ->whereIn('approval_request_logs.aksi', LogAksi::keputusan()))
                ->latest('updated_at')->orderByDesc('id'),
        };
    }

    private function detail(ApprovalRequest $approval, ?string $message = null): JsonResponse
    {
        $approval->load(['pengaju:id,name', 'flow:id,nama', 'steps.decider:id,name', 'targets', 'logs.user:id,name']);

        return response()->json(array_filter([
            'message' => $message,
            'data' => (new ApprovalRequestDetailResource($approval))->resolve(request()),
        ], fn ($x) => $x !== null));
    }

    /** @param array<string, mixed> $v */
    private function catatan(array $v): ?string
    {
        $c = trim((string) ($v['catatan'] ?? ''));

        return $c === '' ? null : $c;
    }
}
