<?php

namespace App\Services\Pengadaan;

use App\Actions\Approval\ApprovalRouting;
use App\Actions\Approval\CancelApprovalRequest;
use App\Actions\Approval\ResubmitApprovalRequest;
use App\Actions\Approval\SubmitApprovalRequest;
use App\Enums\Approval\ApprovalStatus;
use App\Enums\Approval\JenisDokumen;
use App\Enums\Approval\Keputusan;
use App\Enums\Pengadaan\AksiPermintaan;
use App\Enums\Pengadaan\PrioritasPermintaan;
use App\Enums\Pengadaan\StatusPermintaan;
use App\Exceptions\ApprovalException;
use App\Models\ApprovalRequest;
use App\Models\ProcurementRequest;
use App\Models\Supplier;
use App\Models\User;
use App\Services\AuditLogService;
use App\Support\Sequence;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Permintaan Pengadaan. Alur status:
 *   draft --ajukan--> menunggu_tinjauan --(Pusat Persetujuan)--> disetujui | ditolak
 *   menunggu_tinjauan --tarik / dikembalikan--> draft
 *   disetujui --(modul PO, belum ada)--> dikonversi_po
 * Keputusan diambil di Pusat Persetujuan (jenis dokumen permintaan_pengadaan). Status permintaan
 * yang sudah diajukan hanya diubah lewat event approval (listener SinkronPermintaanPengadaan),
 * sehingga aksi dari Kotak Persetujuan (tarik/ajukan ulang) juga selaras.
 */
final class PermintaanPengadaanService
{
    public const MAKS_ITEM = 50;

    public function __construct(
        private readonly MappingProdukPemasokService $mapping,
        private readonly ItemProdukPengadaan $item,
    ) {}

    /** @param  array{search: ?string, status: ?string, prioritas: ?string, nomor: ?string, milikSaya: bool}  $f */
    public function list(array $f, int $page, int $perPage, User $user): LengthAwarePaginator
    {
        return ProcurementRequest::query()
            ->with(['items.product:id,kode_lokal,name,satuan_dasar', 'items.product.packagings', 'logs.user:id,name', 'supplier:id,nama', 'pembuat:id,name', 'approval:id,nomor,status,tahap_aktif', 'purchaseOrders:id,procurement_request_id,nomor,status'])
            ->when($f['nomor'], fn ($q, $n) => $q->where('nomor', $n))
            ->when($f['status'], fn ($q, $s) => $q->where('status', $s))
            ->when($f['prioritas'], fn ($q, $p) => $q->where('prioritas', $p))
            ->when($f['milikSaya'], fn ($q) => $q->where('created_by', $user->id))
            ->when($f['search'], fn ($q, $s) => $q->search($s))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /** @return array<string, int> jumlah per status + total */
    public function ringkasan(): array
    {
        $per = ProcurementRequest::query()->selectRaw('status, COUNT(*) as jumlah')->groupBy('status')->pluck('jumlah', 'status');
        $hasil = ['total' => (int) $per->sum()];
        foreach (StatusPermintaan::cases() as $s) {
            $hasil[$s->value] = (int) ($per[$s->value] ?? 0);
        }

        return $hasil;
    }

    public function opsi(): array
    {
        try {
            app(ApprovalRouting::class)->versionFor(JenisDokumen::PermintaanPengadaan);
            $alurAktif = true;
        } catch (ApprovalException) {
            $alurAktif = false;
        }

        return [
            'prioritas' => array_map(fn ($p) => ['value' => $p->value, 'label' => $p->label()], PrioritasPermintaan::cases()),
            'status' => array_map(fn ($s) => ['value' => $s->value, 'label' => $s->label()], StatusPermintaan::cases()),
            'pemasok' => Supplier::query()->where('is_active', true)->orderBy('nama')->get(['id', 'kode', 'nama'])
                ->map(fn ($s) => ['id' => (string) $s->id, 'kode' => $s->kode, 'nama' => $s->nama])->all(),
            'gudang' => ProcurementRequest::query()->select('gudang')->groupBy('gudang')->orderBy('gudang')->limit(30)->pluck('gudang')->all(),
            'alurPersetujuanAktif' => $alurAktif,
        ];
    }

    public function produk(?string $search): array
    {
        return $this->mapping->produkOpsi($search);
    }

    /** @param  array<string, mixed>  $data  kolom header + items[{drug_product_id, satuan, jumlah_diminta}] */
    public function create(array $data, User $user, bool $ajukan, ?string $catatanAjuan): ProcurementRequest
    {
        $pr = DB::transaction(function () use ($data, $user) {
            $items = $this->item->baku($data['items']);
            $this->periksaPemasok($data['supplier_id'] ?? null, null);
            $tanggal = now()->format('Ymd');

            $pr = ProcurementRequest::create([
                ...collect($data)->except('items')->all(),
                'nomor' => sprintf('PR-%s-%04d', $tanggal, Sequence::next('permintaan_pengadaan:'.$tanggal)),
                'status' => StatusPermintaan::Draft,
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);
            $pr->items()->createMany($items);
            $pr->logs()->create(['aksi' => AksiPermintaan::Dibuat, 'user_id' => $user->id]);
            AuditLogService::record($user->id, 'procurement_request.create', "Permintaan pengadaan {$pr->nomor} dibuat.", null, ['id' => $pr->id]);

            return $pr;
        });

        return $ajukan ? $this->ajukan($pr, $user, $catatanAjuan) : $pr;
    }

    /** @param  array<string, mixed>  $data */
    public function update(ProcurementRequest $pr, array $data, User $user): ProcurementRequest
    {
        return DB::transaction(function () use ($pr, $data, $user) {
            $pr = $this->kunciDraf($pr, 'diubah');
            $items = $this->item->baku($data['items']);
            $this->periksaPemasok($data['supplier_id'] ?? null, $pr);

            $pr->fill([...collect($data)->except('items')->all(), 'updated_by' => $user->id])->save();
            $pr->items()->delete();
            $pr->items()->createMany($items);
            $pr->logs()->create(['aksi' => AksiPermintaan::Diubah, 'user_id' => $user->id]);
            AuditLogService::record($user->id, 'procurement_request.update', "Permintaan pengadaan {$pr->nomor} diubah.", null, ['id' => $pr->id]);

            return $pr;
        });
    }

    public function delete(ProcurementRequest $pr, User $user): void
    {
        DB::transaction(function () use ($pr, $user) {
            $pr = $this->kunciDraf($pr, 'dihapus');
            // Draf yang pernah dikembalikan: tutup pengajuannya agar tidak menggantung di Kotak Persetujuan.
            if ($pr->approval?->status === ApprovalStatus::Dikembalikan) {
                app(CancelApprovalRequest::class)->handle($pr->approval, $user, 'Draf permintaan dihapus pengaju.');
            }
            AuditLogService::record($user->id, 'procurement_request.delete', "Permintaan pengadaan {$pr->nomor} dihapus.", null, ['id' => $pr->id, 'nomor' => $pr->nomor]);
            $pr->delete();
        });
    }

    /** Ajukan draf ke Pusat Persetujuan (atau ajukan ulang pengajuan yang dikembalikan). */
    public function ajukan(ProcurementRequest $pr, User $user, ?string $catatan): ProcurementRequest
    {
        return DB::transaction(function () use ($pr, $user, $catatan) {
            $pr = $this->kunciDraf($pr, 'diajukan');
            $pr->load(['items.product:id,name', 'approval']);
            if ($pr->items->isEmpty()) {
                throw ValidationException::withMessages(['items' => 'Tambahkan minimal satu item sebelum mengajukan.']);
            }
            $isi = $this->isiPengajuan($pr);

            if ($pr->approval?->status === ApprovalStatus::Dikembalikan && $pr->approval->pengaju_id === $user->id) {
                $pr->approval->update(collect($isi)->only(['judul', 'ringkasan', 'unitPengaju'])
                    ->mapWithKeys(fn ($v, $k) => [$k === 'unitPengaju' ? 'unit_pengaju' : $k => $v])->all());
                // Status permintaan diselaraskan listener (event ApprovalRequestResubmitted).
                app(ResubmitApprovalRequest::class)->handle($pr->approval, $user, $catatan);
            } else {
                $approval = app(SubmitApprovalRequest::class)->handle(JenisDokumen::PermintaanPengadaan, $user, $isi, $pr);
                if ($catatan !== null) {
                    $approval->logs()->reorder('id', 'desc')->first()?->update(['catatan' => $catatan]);
                }
                $pr->forceFill([
                    'status' => StatusPermintaan::MenungguTinjauan, 'approval_request_id' => $approval->id,
                    'diajukan_at' => now(), 'diputuskan_at' => null, 'updated_by' => $user->id,
                ])->save();
                $pr->logs()->create(['aksi' => AksiPermintaan::Diajukan, 'user_id' => $user->id, 'catatan' => $catatan]);
            }
            AuditLogService::record($user->id, 'procurement_request.submit', "Permintaan pengadaan {$pr->nomor} diajukan.", null, ['id' => $pr->id]);

            return $pr->refresh();
        });
    }

    /** Tarik pengajuan yang masih menunggu tinjauan; permintaan kembali menjadi draf. */
    public function tarik(ProcurementRequest $pr, User $user, ?string $catatan): ProcurementRequest
    {
        return DB::transaction(function () use ($pr, $user, $catatan) {
            $pr = ProcurementRequest::query()->with('approval')->lockForUpdate()->findOrFail($pr->id);
            if ($pr->status !== StatusPermintaan::MenungguTinjauan) {
                throw ValidationException::withMessages(['status' => "Permintaan berstatus {$pr->status->label()} tidak dapat ditarik."]);
            }
            if ($pr->approval && ! $pr->approval->status->isFinal()) {
                // Status permintaan diselaraskan listener (event ApprovalRequestCancelled).
                app(CancelApprovalRequest::class)->handle($pr->approval, $user, $catatan);
            } else {
                $this->keDraf($pr, AksiPermintaan::Ditarik, $user->id, $catatan);
            }
            AuditLogService::record($user->id, 'procurement_request.withdraw', "Pengajuan permintaan {$pr->nomor} ditarik.", null, ['id' => $pr->id]);

            return $pr->refresh();
        });
    }

    // --- Sinkron dari Pusat Persetujuan (dipanggil listener) -----------------------------------------

    public function sinkronKeputusan(ApprovalRequest $approval, Keputusan $keputusan): void
    {
        $this->sinkron($approval, StatusPermintaan::MenungguTinjauan, function (ProcurementRequest $pr, ?int $userId, ?string $catatan) use ($keputusan) {
            if ($keputusan === Keputusan::Kembalikan) {
                $this->keDraf($pr, AksiPermintaan::Dikembalikan, $userId, $catatan);

                return;
            }
            $setuju = $keputusan === Keputusan::Setuju;
            $pr->forceFill(['status' => $setuju ? StatusPermintaan::Disetujui : StatusPermintaan::Ditolak, 'diputuskan_at' => now()])->save();
            $pr->logs()->create(['aksi' => $setuju ? AksiPermintaan::Disetujui : AksiPermintaan::Ditolak, 'user_id' => $userId, 'catatan' => $catatan]);
        });
    }

    public function sinkronPembatalan(ApprovalRequest $approval): void
    {
        $this->sinkron($approval, StatusPermintaan::MenungguTinjauan, fn (ProcurementRequest $pr, ?int $userId, ?string $catatan) => $this->keDraf($pr, AksiPermintaan::Ditarik, $userId, $catatan));
    }

    public function sinkronPengajuanUlang(ApprovalRequest $approval): void
    {
        $this->sinkron($approval, StatusPermintaan::Draft, function (ProcurementRequest $pr, ?int $userId, ?string $catatan) {
            $pr->forceFill(['status' => StatusPermintaan::MenungguTinjauan, 'diajukan_at' => now()])->save();
            $pr->logs()->create(['aksi' => AksiPermintaan::Diajukan, 'user_id' => $userId, 'catatan' => $catatan]);
        });
    }

    // ---------------------------------------------------------------------------------------------

    /** @param  callable(ProcurementRequest, ?int, ?string): void  $ubah */
    private function sinkron(ApprovalRequest $approval, StatusPermintaan $harus, callable $ubah): void
    {
        if ($approval->jenis_dokumen !== JenisDokumen::PermintaanPengadaan) {
            return;
        }
        DB::transaction(function () use ($approval, $harus, $ubah) {
            $pr = ProcurementRequest::query()->where('approval_request_id', $approval->id)->lockForUpdate()->first();
            if ($pr === null || $pr->status !== $harus) {
                return;
            }
            $log = $approval->logs()->reorder('id', 'desc')->first();
            $ubah($pr, $log?->user_id, $log?->catatan);
        });
    }

    private function keDraf(ProcurementRequest $pr, AksiPermintaan $aksi, ?int $userId, ?string $catatan): void
    {
        $pr->forceFill(['status' => StatusPermintaan::Draft, 'diputuskan_at' => null])->save();
        $pr->logs()->create(['aksi' => $aksi, 'user_id' => $userId, 'catatan' => $catatan]);
    }

    private function kunciDraf(ProcurementRequest $pr, string $aksi): ProcurementRequest
    {
        $pr = ProcurementRequest::query()->with('approval')->lockForUpdate()->findOrFail($pr->id);
        if ($pr->status !== StatusPermintaan::Draft) {
            throw ValidationException::withMessages(['status' => "Hanya draf yang dapat {$aksi} (status saat ini: {$pr->status->label()})."]);
        }

        return $pr;
    }

    private function periksaPemasok(?int $id, ?ProcurementRequest $lama): void
    {
        if ($id === null || $lama?->supplier_id === $id) {
            return;
        }
        if (! Supplier::query()->whereKey($id)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['pemasokId' => 'Pemasok tidak ditemukan atau sedang diarsipkan.']);
        }
    }

    /** @return array{nomorDokumen: string, judul: string, ringkasan: string, unitPengaju: string, tautan: string} */
    private function isiPengajuan(ProcurementRequest $pr): array
    {
        $daftar = $pr->items->map(fn ($i) => ($i->product?->name ?? 'Produk').' '.$i->jumlah_diminta.' '.$i->satuan)->implode(', ');
        $untuk = $pr->dibutuhkan_untuk ?? $pr->gudang;
        $kapan = $pr->dibutuhkan_pada ? ', dibutuhkan '.$pr->dibutuhkan_pada->format('d/m/Y') : '';

        return [
            'nomorDokumen' => $pr->nomor,
            'judul' => mb_substr("Permintaan {$pr->items->count()} item untuk {$untuk}", 0, 200),
            'ringkasan' => mb_substr("Prioritas {$pr->prioritas->label()}{$kapan}, gudang {$pr->gudang}. Item: {$daftar}.", 0, 2000),
            'unitPengaju' => mb_substr($untuk, 0, 120),
            'tautan' => '/permintaan-pengadaan?nomor='.rawurlencode($pr->nomor),
        ];
    }
}
