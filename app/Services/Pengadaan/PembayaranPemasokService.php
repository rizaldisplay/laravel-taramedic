<?php

namespace App\Services\Pengadaan;

use App\Actions\Approval\ApprovalRouting;
use App\Actions\Approval\CancelApprovalRequest;
use App\Actions\Approval\SubmitApprovalRequest;
use App\Enums\Approval\JenisDokumen;
use App\Enums\Approval\Keputusan;
use App\Enums\Pengadaan\AksiPembayaran;
use App\Enums\Pengadaan\MetodeBayarPemasok;
use App\Enums\Pengadaan\StatusFaktur;
use App\Enums\Pengadaan\StatusPembayaran;
use App\Exceptions\ApprovalException;
use App\Models\ApprovalRequest;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\SupplierPaymentAllocation;
use App\Models\User;
use App\Services\AuditLogService;
use App\Support\Sequence;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pembayaran Pemasok (alokasi pembayaran ke faktur). Hanya mencatat keputusan; tidak ada transfer uang. Alur status:
 *   draft --ajukan--> menunggu_persetujuan --(Pusat Persetujuan, jenis pembayaran_pemasok)--> dialokasikan | ditolak
 *   menunggu_persetujuan --tarik--> draft;  draft --batalkan--> dibatalkan
 * Satu pembayaran = satu pemasok, dialokasikan ke faktur pemasok itu yang belum lunas. Batas per faktur:
 *   nominal <= sisa tagihan - alokasi pembayaran lain yang sedang menunggu persetujuan.
 * Draft tidak memakai jatah; saat diajukan, batas dicek ulang di dalam kunci baris faktur dan nominalnya DICADANGKAN.
 * Saat disetujui (listener SinkronPembayaranPemasok) setiap alokasi diterapkan ke faktur lewat
 * FakturPemasokService::terapkanPembayaran. Keputusan pembayaran final (Setuju/Tolak), tanpa "kembalikan".
 */
final class PembayaranPemasokService
{
    public const MAKS_ALOKASI = 50;

    /** Relasi yang dibutuhkan PembayaranResource. */
    public const RELASI = [
        'allocations.faktur:id,nomor,nomor_faktur,jatuh_tempo,total,dibayar,status', 'logs.user:id,name',
        'supplier:id,kode,nama', 'pembuat:id,name', 'approval:id,nomor,status,tahap_aktif',
    ];

    public function __construct(private readonly FakturPemasokService $faktur) {}

    /** @param  array{search: ?string, status: ?string, nomor: ?string}  $f */
    public function list(array $f, int $page, int $perPage): LengthAwarePaginator
    {
        return SupplierPayment::query()
            ->with(self::RELASI)
            ->when($f['nomor'], fn ($q, $n) => $q->where('nomor', $n))
            ->when($f['status'], fn ($q, $s) => $q->where('status', $s))
            ->when($f['search'], fn ($q, $s) => $q->search($s))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /** @return array<string, int|float> jumlah per status + total, dan nominal yang sudah dialokasikan / menunggu */
    public function ringkasan(): array
    {
        $per = SupplierPayment::query()->selectRaw('status, COUNT(*) as jumlah')->groupBy('status')->pluck('jumlah', 'status');
        $hasil = ['total' => (int) $per->sum()];
        foreach (StatusPembayaran::cases() as $s) {
            $hasil[$s->value] = (int) ($per[$s->value] ?? 0);
        }
        $hasil['nominalMenunggu'] = round((float) SupplierPayment::query()->where('status', StatusPembayaran::MenungguPersetujuan->value)->sum('total'), 2);

        return $hasil;
    }

    /**
     * Pemasok yang punya faktur terbuka + faktur itu dengan nominal yang masih bisa dialokasikan.
     *
     * @return array{pemasok: list<array<string, mixed>>, metodeBayar: list<array{kode: string, label: string}>, alurPersetujuanAktif: bool}
     */
    public function opsi(): array
    {
        try {
            app(ApprovalRouting::class)->versionFor(JenisDokumen::PembayaranPemasok);
            $alurAktif = true;
        } catch (ApprovalException) {
            $alurAktif = false;
        }

        $faktur = SupplierInvoice::query()
            ->whereIn('status', [StatusFaktur::BelumDibayar->value, StatusFaktur::DibayarSebagian->value])
            ->with(['supplier:id,kode,nama', 'alokasiDiproses'])
            ->orderBy('jatuh_tempo')->orderBy('id')->limit(500)->get();

        $pemasok = [];
        foreach ($faktur as $f) {
            $bisa = $f->sisaSen() - $f->alokasiDiproses->sum(fn ($a) => SupplierInvoice::sen($a->jumlah));
            if ($bisa <= 0) {
                continue;
            }
            $pemasok[$f->supplier_id] ??= [
                'id' => (string) $f->supplier_id, 'kode' => $f->supplier?->kode ?? '', 'nama' => $f->supplier?->nama ?? '', 'faktur' => [],
            ];
            $pemasok[$f->supplier_id]['faktur'][] = [
                'id' => (string) $f->id,
                'nomor' => $f->nomor,
                'nomorFaktur' => $f->nomor_faktur,
                'gudang' => $f->gudang,
                'jatuhTempo' => $f->jatuh_tempo?->format('Y-m-d'),
                'lewatJatuhTempo' => $f->jatuh_tempo !== null && $f->jatuh_tempo->lt(today()),
                'total' => (float) $f->total,
                'sisa' => $f->sisaSen() / 100,
                'bisaDialokasikan' => $bisa / 100,
            ];
        }

        return [
            'pemasok' => collect($pemasok)->sortBy('nama')->values()->all(),
            'metodeBayar' => MetodeBayarPemasok::opsi(),
            'alurPersetujuanAktif' => $alurAktif,
        ];
    }

    /** @param  array<string, mixed>  $data  kolom header + alokasi (lihat PembayaranRequest::kolom) */
    public function create(array $data, User $user, bool $ajukan): SupplierPayment
    {
        $pembayaran = DB::transaction(function () use ($data, $user) {
            [$alokasi, $total] = $this->siapkan($data, null);
            $tanggal = now()->format('Ymd');

            $pembayaran = SupplierPayment::create([
                ...$this->header($data),
                'nomor' => sprintf('PAY-%s-%04d', $tanggal, Sequence::next('pembayaran_pemasok:'.$tanggal)),
                'total' => $total,
                'status' => StatusPembayaran::Draft,
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);
            $pembayaran->allocations()->createMany($alokasi);
            $pembayaran->logs()->create(['aksi' => AksiPembayaran::Dibuat, 'user_id' => $user->id]);
            AuditLogService::record($user->id, 'supplier_payment.create', "Pembayaran pemasok {$pembayaran->nomor} dibuat.", null, [
                'id' => $pembayaran->id, 'supplier_id' => $pembayaran->supplier_id, 'total' => $total,
            ]);

            return $pembayaran;
        });

        return $ajukan ? $this->ajukan($pembayaran, $user, null) : $pembayaran->refresh();
    }

    /** @param  array<string, mixed>  $data */
    public function update(SupplierPayment $pembayaran, array $data, User $user): SupplierPayment
    {
        return DB::transaction(function () use ($pembayaran, $data, $user) {
            $pembayaran = $this->kunciDraft($pembayaran, 'diubah');
            if ((int) $data['supplier_id'] !== (int) $pembayaran->supplier_id) {
                throw ValidationException::withMessages(['pemasokId' => 'Pemasok tidak dapat diganti. Batalkan draft ini dan catat pembayaran baru.']);
            }
            [$alokasi, $total] = $this->siapkan($data, $pembayaran->id);

            $pembayaran->fill([...$this->header($data), 'total' => $total, 'updated_by' => $user->id])->save();
            $pembayaran->allocations()->delete();
            $pembayaran->allocations()->createMany($alokasi);
            $pembayaran->logs()->create(['aksi' => AksiPembayaran::Diubah, 'user_id' => $user->id]);
            AuditLogService::record($user->id, 'supplier_payment.update', "Draft pembayaran pemasok {$pembayaran->nomor} diubah.", null, ['id' => $pembayaran->id]);

            return $pembayaran->refresh();
        });
    }

    /** Ajukan draft ke Pusat Persetujuan; nominal dicek ulang di dalam kunci faktur lalu dicadangkan. */
    public function ajukan(SupplierPayment $pembayaran, User $user, ?string $catatan): SupplierPayment
    {
        return DB::transaction(function () use ($pembayaran, $user, $catatan) {
            $pembayaran = $this->kunciDraft($pembayaran, 'diajukan');
            $pembayaran->load(['allocations', 'supplier']);
            if ($pembayaran->allocations->isEmpty()) {
                throw ValidationException::withMessages(['alokasi' => 'Alokasikan ke minimal satu faktur sebelum mengajukan.']);
            }
            $data = [
                'supplier_id' => $pembayaran->supplier_id,
                'tanggal_bayar' => $pembayaran->tanggal_bayar->format('Y-m-d'),
                'alokasi' => $pembayaran->allocations->map(fn (SupplierPaymentAllocation $a) => [
                    'supplier_invoice_id' => $a->supplier_invoice_id, 'jumlah' => (string) $a->jumlah,
                ])->all(),
            ];
            $this->siapkan($data, $pembayaran->id, kunci: true);

            $approval = app(SubmitApprovalRequest::class)->handle(JenisDokumen::PembayaranPemasok, $user, $this->isiPengajuan($pembayaran), $pembayaran);
            if ($catatan !== null) {
                $approval->logs()->reorder('id', 'desc')->first()?->update(['catatan' => $catatan]);
            }
            $pembayaran->forceFill([
                'status' => StatusPembayaran::MenungguPersetujuan, 'approval_request_id' => $approval->id,
                'diajukan_at' => now(), 'diputuskan_at' => null, 'updated_by' => $user->id,
            ])->save();
            $pembayaran->logs()->create(['aksi' => AksiPembayaran::Diajukan, 'user_id' => $user->id, 'catatan' => $catatan]);
            AuditLogService::record($user->id, 'supplier_payment.submit', "Pembayaran pemasok {$pembayaran->nomor} diajukan.", null, ['id' => $pembayaran->id]);

            return $pembayaran->refresh();
        });
    }

    /** Tarik pengajuan yang masih menunggu; kembali menjadi draft dan cadangan dilepas. */
    public function tarik(SupplierPayment $pembayaran, User $user, ?string $catatan): SupplierPayment
    {
        return DB::transaction(function () use ($pembayaran, $user, $catatan) {
            $pembayaran = SupplierPayment::query()->with('approval')->lockForUpdate()->findOrFail($pembayaran->id);
            if ($pembayaran->status !== StatusPembayaran::MenungguPersetujuan) {
                throw ValidationException::withMessages(['status' => "Pembayaran berstatus {$pembayaran->status->label()} tidak dapat ditarik."]);
            }
            if ($pembayaran->approval && ! $pembayaran->approval->status->isFinal()) {
                // Status diselaraskan listener (event ApprovalRequestCancelled).
                app(CancelApprovalRequest::class)->handle($pembayaran->approval, $user, $catatan);
            } else {
                $this->keDraft($pembayaran, $user->id, $catatan);
            }
            AuditLogService::record($user->id, 'supplier_payment.withdraw', "Pengajuan pembayaran {$pembayaran->nomor} ditarik.", null, ['id' => $pembayaran->id]);

            return $pembayaran->refresh();
        });
    }

    /** Draft yang tidak jadi dibayar ditandai dibatalkan (tetap tersimpan sebagai jejak). */
    public function batalkan(SupplierPayment $pembayaran, User $user, ?string $alasan): SupplierPayment
    {
        return DB::transaction(function () use ($pembayaran, $user, $alasan) {
            $pembayaran = $this->kunciDraft($pembayaran, 'dibatalkan');
            $pembayaran->forceFill([
                'status' => StatusPembayaran::Dibatalkan, 'dibatalkan_at' => now(), 'alasan_batal' => $alasan, 'updated_by' => $user->id,
            ])->save();
            $pembayaran->logs()->create(['aksi' => AksiPembayaran::Dibatalkan, 'user_id' => $user->id, 'catatan' => $alasan]);
            AuditLogService::record($user->id, 'supplier_payment.cancel', "Draft pembayaran pemasok {$pembayaran->nomor} dibatalkan.", null, ['id' => $pembayaran->id]);

            return $pembayaran->refresh();
        });
    }

    // --- Sinkron dari Pusat Persetujuan (dipanggil listener) -----------------------------------------

    public function sinkronKeputusan(ApprovalRequest $approval, Keputusan $keputusan): void
    {
        $this->sinkron($approval, function (SupplierPayment $pembayaran, ?int $userId, ?string $catatan) use ($keputusan) {
            if ($keputusan !== Keputusan::Setuju) {
                // Jenis ini tidak bisa dikembalikan; selain Setuju berarti Tolak.
                $pembayaran->forceFill(['status' => StatusPembayaran::Ditolak, 'diputuskan_at' => now()])->save();
                $pembayaran->logs()->create(['aksi' => AksiPembayaran::Ditolak, 'user_id' => $userId, 'catatan' => $catatan]);

                return;
            }

            // Disetujui: nominal sudah dicadangkan sejak diajukan. Faktur dikunci berurutan (id) agar bebas deadlock.
            $alokasi = $pembayaran->allocations->keyBy('supplier_invoice_id');
            $faktur = SupplierInvoice::query()->whereIn('id', $alokasi->keys())->orderBy('id')->lockForUpdate()->get();
            $diterapkan = 0;
            foreach ($faktur as $f) {
                $diterapkan += $this->faktur->terapkanPembayaran($f, $pembayaran, SupplierInvoice::sen($alokasi[$f->id]->jumlah), $userId);
            }
            $pembayaran->forceFill(['status' => StatusPembayaran::Dialokasikan, 'diputuskan_at' => now()])->save();
            $pembayaran->logs()->create(['aksi' => AksiPembayaran::Disetujui, 'user_id' => $userId, 'catatan' => $catatan]);
            AuditLogService::record($userId, 'supplier_payment.approved', "Pembayaran pemasok {$pembayaran->nomor} disetujui dan dialokasikan.", null, [
                'id' => $pembayaran->id, 'total' => (string) $pembayaran->total, 'diterapkan' => number_format($diterapkan / 100, 2, '.', ''),
            ]);
        });
    }

    public function sinkronPembatalan(ApprovalRequest $approval): void
    {
        $this->sinkron($approval, fn (SupplierPayment $p, ?int $userId, ?string $catatan) => $this->keDraft($p, $userId, $catatan));
    }

    // ---------------------------------------------------------------------------------------------

    /** @param  array<string, mixed>  $data */
    private function header(array $data): array
    {
        return collect($data)->only(['supplier_id', 'tanggal_bayar', 'metode', 'referensi', 'catatan'])->all();
    }

    /**
     * Validasi pemasok & alokasi. Dengan $kunci baris faktur dikunci (dipakai saat pengajuan).
     *
     * @param  array<string, mixed>  $data
     * @return array{0: list<array{supplier_invoice_id: int, jumlah: string}>, 1: string}
     */
    private function siapkan(array $data, ?int $kecualiPembayaranId, bool $kunci = false): array
    {
        if (! Supplier::query()->whereKey($data['supplier_id'])->exists()) {
            throw ValidationException::withMessages(['pemasokId' => 'Pemasok tidak ditemukan.']);
        }
        $ids = array_map(fn ($a) => (int) $a['supplier_invoice_id'], $data['alokasi']);
        if (count($ids) !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['alokasi' => 'Faktur yang sama dipilih lebih dari sekali.']);
        }
        $q = SupplierInvoice::query()->whereIn('id', $ids)->orderBy('id');
        /** @var Collection<int, SupplierInvoice> $faktur */
        $faktur = ($kunci ? $q->lockForUpdate() : $q)->get()->keyBy('id');
        $diproses = $this->diproses($ids, $kecualiPembayaranId);

        $alokasi = [];
        $total = 0;
        foreach ($data['alokasi'] as $i => $a) {
            $f = $faktur[(int) $a['supplier_invoice_id']] ?? null;
            if ($f === null || $f->supplier_id !== (int) $data['supplier_id']) {
                throw ValidationException::withMessages(["alokasi.{$i}.fakturId" => 'Faktur tidak ditemukan untuk pemasok ini.']);
            }
            if (! $f->status->bisaDibayar()) {
                throw ValidationException::withMessages(["alokasi.{$i}.fakturId" => "Faktur {$f->nomor_faktur} berstatus {$f->status->label()} dan tidak dapat dibayar."]);
            }
            if ($data['tanggal_bayar'] < $f->tanggal_faktur->format('Y-m-d')) {
                throw ValidationException::withMessages(['tanggalBayar' => "Tanggal bayar tidak boleh sebelum tanggal faktur {$f->nomor_faktur}."]);
            }
            $jumlah = SupplierInvoice::sen($a['jumlah']);
            $batas = max(0, $f->sisaSen() - ($diproses[$f->id] ?? 0));
            if ($jumlah > $batas) {
                throw ValidationException::withMessages(["alokasi.{$i}.jumlah" => "Melebihi sisa yang bisa dibayar untuk {$f->nomor_faktur} (Rp ".number_format($batas / 100, 2, ',', '.').').']);
            }
            $alokasi[] = ['supplier_invoice_id' => $f->id, 'jumlah' => number_format($jumlah / 100, 2, '.', '')];
            $total += $jumlah;
        }

        return [$alokasi, number_format($total / 100, 2, '.', '')];
    }

    /**
     * Nominal yang dicadangkan pembayaran lain yang menunggu persetujuan, per faktur (sen).
     *
     * @param  list<int>  $fakturIds
     * @return array<int, int>
     */
    private function diproses(array $fakturIds, ?int $kecualiPembayaranId): array
    {
        return SupplierPaymentAllocation::query()->whereIn('supplier_invoice_id', $fakturIds)
            ->whereHas('pembayaran', fn ($q) => $q->where('status', StatusPembayaran::MenungguPersetujuan->value)
                ->when($kecualiPembayaranId, fn ($q, $id) => $q->whereKeyNot($id)))
            ->get(['supplier_invoice_id', 'jumlah'])
            ->groupBy('supplier_invoice_id')
            ->map(fn ($baris) => $baris->sum(fn ($a) => SupplierInvoice::sen($a->jumlah)))
            ->all();
    }

    /** @param  callable(SupplierPayment, ?int, ?string): void  $ubah */
    private function sinkron(ApprovalRequest $approval, callable $ubah): void
    {
        if ($approval->jenis_dokumen !== JenisDokumen::PembayaranPemasok) {
            return;
        }
        DB::transaction(function () use ($approval, $ubah) {
            $pembayaran = SupplierPayment::query()->with('allocations')->where('approval_request_id', $approval->id)->lockForUpdate()->first();
            if ($pembayaran === null || $pembayaran->status !== StatusPembayaran::MenungguPersetujuan) {
                return;
            }
            $log = $approval->logs()->reorder('id', 'desc')->first();
            $ubah($pembayaran, $log?->user_id, $log?->catatan);
        });
    }

    private function keDraft(SupplierPayment $pembayaran, ?int $userId, ?string $catatan): void
    {
        $pembayaran->forceFill(['status' => StatusPembayaran::Draft, 'diputuskan_at' => null])->save();
        $pembayaran->logs()->create(['aksi' => AksiPembayaran::Ditarik, 'user_id' => $userId, 'catatan' => $catatan]);
    }

    private function kunciDraft(SupplierPayment $pembayaran, string $aksi): SupplierPayment
    {
        $pembayaran = SupplierPayment::query()->lockForUpdate()->findOrFail($pembayaran->id);
        if ($pembayaran->status !== StatusPembayaran::Draft) {
            throw ValidationException::withMessages(['status' => "Hanya draft yang dapat {$aksi} (status saat ini: {$pembayaran->status->label()})."]);
        }

        return $pembayaran;
    }

    /** @return array{nomorDokumen: string, judul: string, ringkasan: string, unitPengaju: string, tautan: string} */
    private function isiPengajuan(SupplierPayment $pembayaran): array
    {
        $pembayaran->loadMissing('allocations.faktur:id,nomor_faktur');
        $rp = fn ($n) => 'Rp '.number_format((float) $n, 0, ',', '.');
        $daftar = $pembayaran->allocations->map(fn (SupplierPaymentAllocation $a) => ($a->faktur?->nomor_faktur ?? '-').' '.$rp($a->jumlah))->implode('; ');

        return [
            'nomorDokumen' => $pembayaran->nomor,
            'judul' => mb_substr("Pembayaran {$rp($pembayaran->total)} ke {$pembayaran->supplier->nama}", 0, 200),
            'ringkasan' => mb_substr("{$pembayaran->metode->label()}, tanggal {$pembayaran->tanggal_bayar->format('d-m-Y')}. Alokasi: {$daftar}.", 0, 2000),
            'unitPengaju' => 'Pembelian & Pengadaan',
            'tautan' => '/pembayaran?nomor='.rawurlencode($pembayaran->nomor),
        ];
    }
}
