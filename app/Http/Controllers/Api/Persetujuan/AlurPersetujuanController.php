<?php

namespace App\Http\Controllers\Api\Persetujuan;

use App\Actions\Approval\SaveApprovalFlow;
use App\Actions\Approval\ToggleApprovalFlow;
use App\Enums\Approval\JenisDokumen;
use App\Enums\Approval\Keputusan;
use App\Enums\Approval\TargetType;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Resources\Approval\ApprovalFlowResource;
use App\Models\ApprovalFlow;
use App\Models\User;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Alur Persetujuan: rancang, terbitkan (berversi), dan aktifkan alur. Khusus admin. */
class AlurPersetujuanController extends Controller
{
    public function options(): JsonResponse
    {
        Gate::authorize('manage', ApprovalFlow::class);

        return response()->json(['data' => [
            'jenisDokumen' => array_map(fn (JenisDokumen $j) => [
                ...$j->toOption(),
                'keputusan' => array_map(fn (Keputusan $k) => $k->label(), $j->keputusan()),
            ], JenisDokumen::cases()),
            'peran' => array_map(fn (UserRole $r) => ['value' => $r->value, 'label' => $r->label()], UserRole::cases()),
            'pengguna' => User::query()->whereNotNull('role')->orderBy('name')->limit(500)->get(['id', 'name', 'username', 'role'])
                ->map(fn (User $u) => ['value' => (string) $u->id, 'label' => $u->name, 'username' => $u->username, 'peran' => $u->role?->label()])
                ->values(),
        ]]);
    }

    public function index(): JsonResponse
    {
        Gate::authorize('manage', ApprovalFlow::class);

        $flows = ApprovalFlow::query()->with(['versions.publisher:id,name', 'updater:id,name'])
            ->orderByDesc('aktif')->orderBy('nama')->get();

        return response()->json(['data' => ApprovalFlowResource::collection($flows)->resolve()]);
    }

    public function store(Request $request, SaveApprovalFlow $action): JsonResponse
    {
        Gate::authorize('manage', ApprovalFlow::class);
        [$data, $terbitkan, $aktif] = $this->validated($request);

        $flow = $action->handle(null, $data, $request->user(), $terbitkan, $aktif);

        return $this->respond($flow, $terbitkan ? 'Alur diterbitkan.' : 'Draf alur tersimpan.', 201);
    }

    public function update(Request $request, ApprovalFlow $flow, SaveApprovalFlow $action): JsonResponse
    {
        Gate::authorize('manage', ApprovalFlow::class);
        [$data, $terbitkan, $aktif] = $this->validated($request);

        $flow = $action->handle($flow, $data, $request->user(), $terbitkan, $aktif);

        return $this->respond($flow, $terbitkan ? "Alur diterbitkan sebagai versi {$flow->versi_terbit}." : 'Draf alur tersimpan.');
    }

    public function toggle(Request $request, ApprovalFlow $flow, ToggleApprovalFlow $action): JsonResponse
    {
        Gate::authorize('manage', ApprovalFlow::class);
        $v = $request->validate(['aktif' => ['required', 'boolean']]);

        $flow = $action->handle($flow, (bool) $v['aktif'], $request->user());

        return $this->respond($flow, $flow->aktif ? 'Alur diaktifkan.' : 'Alur dinonaktifkan.');
    }

    /** @return array{0: array<string, mixed>, 1: bool, 2: bool} */
    private function validated(Request $request): array
    {
        $v = $request->validate([
            'nama' => ['required', 'string', 'min:3', 'max:150'],
            'jenisDokumen' => ['required', 'array', 'min:1', 'max:20'],
            'jenisDokumen.*' => ['required', 'distinct', Rule::enum(JenisDokumen::class)],
            'tahapan' => ['required', 'array', 'min:1', 'max:10'],
            'tahapan.*.nama' => ['required', 'string', 'max:100'],
            'tahapan.*.targets' => ['required', 'array', 'min:1', 'max:10'],
            'tahapan.*.targets.*.type' => ['required', Rule::enum(TargetType::class)],
            'tahapan.*.targets.*.value' => ['required', 'string', 'max:50', function (string $attr, mixed $value, Closure $fail) use ($request) {
                $type = data_get($request->all(), str_replace('.value', '.type', $attr));
                $ok = match ($type) {
                    TargetType::Peran->value => UserRole::tryFrom((string) $value) !== null,
                    TargetType::Pengguna->value => ctype_digit((string) $value) && User::query()->whereKey((int) $value)->whereNotNull('role')->exists(),
                    default => true, // tipe tidak valid sudah ditolak aturan type
                };
                if (! $ok) {
                    $fail('Penyetuju tidak ditemukan.');
                }
            }],
            'terbitkan' => ['sometimes', 'boolean'],
            'aktif' => ['sometimes', 'boolean'],
        ], [
            'tahapan.*.nama.required' => 'Nama tahap wajib diisi.',
            'tahapan.*.targets.required' => 'Setiap tahap wajib punya minimal satu penyetuju.',
            'jenisDokumen.required' => 'Pilih minimal satu jenis dokumen.',
        ]);

        $tahapan = array_map(fn (array $t) => [
            'nama' => trim($t['nama']),
            'targets' => array_values(collect($t['targets'])
                ->map(fn (array $x) => ['type' => $x['type'], 'value' => (string) $x['value']])
                ->unique(fn (array $x) => $x['type'].':'.$x['value'])->all()),
        ], array_values($v['tahapan']));

        return [
            ['nama' => trim($v['nama']), 'jenisDokumen' => array_values($v['jenisDokumen']), 'tahapan' => $tahapan],
            (bool) ($v['terbitkan'] ?? false),
            (bool) ($v['aktif'] ?? false),
        ];
    }

    private function respond(ApprovalFlow $flow, string $message, int $status = 200): JsonResponse
    {
        $flow->load(['versions.publisher:id,name', 'updater:id,name']);

        return response()->json(['message' => $message, 'data' => (new ApprovalFlowResource($flow))->resolve()], $status);
    }
}
