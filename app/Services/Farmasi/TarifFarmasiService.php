<?php

namespace App\Services\Farmasi;

use App\Actions\Masterdata\TarifObat\EnsureNoTarifOverlapAction;
use App\Actions\Masterdata\TarifObat\RecordTarifHistoryAction;
use App\Enums\Farmasi\StatusTarifFarmasi;
use App\Enums\Patient\Penjamin;
use App\Exceptions\TarifObatConflictException;
use App\Http\Resources\Farmasi\TarifFarmasiResource;
use App\Models\DrugPrice;
use App\Models\DrugPriceHistory;
use App\Models\DrugProduct;
use App\Services\AuditLogService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Tarif obat (tabel drug_prices) untuk halaman Master Farmasi › Tarif Obat. Aturan tumpang tindih dan riwayat
 * sama dengan endpoint lama /farmasi/tarif-obat; tambahan: diskon, pajak, dan status Diarsipkan.
 */
final class TarifFarmasiService
{
    public function __construct(
        private readonly EnsureNoTarifOverlapAction $overlap,
        private readonly RecordTarifHistoryAction $history,
    ) {}

    /** @param array{status?: ?string, penjamin?: ?string} $filters */
    public function list(string $term, array $filters, int $page, int $perPage): LengthAwarePaginator
    {
        return DrugPrice::query()->with('product:id,name,kode_lokal')
            ->when($term !== '', fn (Builder $q) => $q->search($term))
            ->when($filters['penjamin'] ?? null, fn (Builder $q, string $p) => $q->where('penjamin', $p))
            ->when($filters['status'] ?? null, fn (Builder $q, string $s) => match ($s) {
                'aktif' => $q->where('is_active', true),
                'nonaktif' => $q->where('is_active', false)->whereNull('diarsipkan_at'),
                default => $q->whereNotNull('diarsipkan_at'),
            })
            ->orderBy(DrugProduct::select('name')->whereColumn('drug_products.id', 'drug_prices.drug_product_id'))
            ->orderBy('penjamin')->orderBy('satuan')->orderByDesc('berlaku_mulai')->orderBy('id')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    public function riwayat(string $term, ?string $jenisPerubahan, int $page, int $perPage): LengthAwarePaginator
    {
        $aksi = match ($jenisPerubahan) {
            'Tarif Baru' => ['dibuat'],
            'Perubahan Tarif' => ['diubah'],
            'Perubahan Status' => ['diaktifkan', 'dinonaktifkan', 'diarsipkan'],
            default => null,
        };

        return DrugPriceHistory::query()->with('price.product:id,name,kode_lokal')
            ->when($aksi, fn (Builder $q) => $q->whereIn('aksi', $aksi))
            ->when($term !== '', fn (Builder $q) => $q->whereHas('price', fn (Builder $p) => $p->search($term)))
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /** @param array<string, mixed> $attrs kolom drug_prices */
    public function buat(array $attrs, StatusTarifFarmasi $status, ?int $userId): DrugPrice
    {
        $tarif = DB::transaction(function () use ($attrs, $status, $userId) {
            $obat = DrugProduct::whereKey($attrs['drug_product_id'])->lockForUpdate()->firstOrFail();
            if (! $obat->is_active) {
                throw new TarifObatConflictException('produkId', 'Produk diarsipkan tidak dapat diberi tarif baru.');
            }
            if ($status === StatusTarifFarmasi::Aktif) {
                $this->cekBentrok($attrs, null);
            }

            $tarif = DrugPrice::create([
                ...$attrs,
                'is_active' => $status === StatusTarifFarmasi::Aktif,
                'diarsipkan_at' => $status === StatusTarifFarmasi::Diarsipkan ? now() : null,
            ]);
            $perubahan = $this->history->forCreate($tarif);
            $perubahan[array_key_last($perubahan)]['ke'] = $status->value;
            $this->history->execute($tarif, 'dibuat', $userId, $perubahan);

            return $tarif;
        });

        $this->setelahSimpan($tarif, 'dibuat', $userId);

        return $tarif->load('product:id,name,kode_lokal');
    }

    /** @param array<string, mixed> $attrs kolom drug_prices */
    public function ubah(DrugPrice $tarif, array $attrs, StatusTarifFarmasi $status, ?int $userId): DrugPrice
    {
        if ((int) $attrs['drug_product_id'] !== (int) $tarif->drug_product_id) {
            throw new TarifObatConflictException('produkId', 'Produk tidak dapat diubah. Arsipkan tarif ini lalu buat tarif baru untuk produk lain.');
        }

        [$tarif, $berubah] = DB::transaction(function () use ($tarif, $attrs, $status, $userId) {
            DrugProduct::whereKey($tarif->drug_product_id)->lockForUpdate()->first();
            $tarif = DrugPrice::whereKey($tarif->id)->lockForUpdate()->firstOrFail();
            $statusLama = TarifFarmasiResource::statusOf($tarif);

            if ($status === StatusTarifFarmasi::Aktif) {
                $this->cekBentrok($attrs, $tarif->id);
            }

            $tarif->fill($attrs);
            $perubahan = $this->history->diff($tarif);
            if ($statusLama !== $status->value) {
                $perubahan[] = ['field' => 'status', 'label' => 'Status', 'dari' => $statusLama, 'ke' => $status->value];
            }
            if ($perubahan === []) {
                return [$tarif, false];
            }

            $tarif->is_active = $status === StatusTarifFarmasi::Aktif;
            $tarif->diarsipkan_at = $status === StatusTarifFarmasi::Diarsipkan ? ($tarif->diarsipkan_at ?? now()) : null;
            $tarif->save();
            $this->history->execute($tarif, 'diubah', $userId, $perubahan);

            return [$tarif, true];
        });

        if ($berubah) {
            $this->setelahSimpan($tarif, 'diubah', $userId);
        }

        return $tarif->load('product:id,name,kode_lokal');
    }

    public function status(DrugPrice $tarif, StatusTarifFarmasi $status, ?int $userId): DrugPrice
    {
        [$tarif, $aksi] = DB::transaction(function () use ($tarif, $status, $userId) {
            DrugProduct::whereKey($tarif->drug_product_id)->lockForUpdate()->first();
            $tarif = DrugPrice::whereKey($tarif->id)->lockForUpdate()->firstOrFail();
            $lama = TarifFarmasiResource::statusOf($tarif);
            if ($lama === $status->value) {
                return [$tarif, null]; // idempoten
            }

            if ($status === StatusTarifFarmasi::Aktif) {
                $this->overlap->execute(
                    (int) $tarif->drug_product_id, $tarif->penjamin, $tarif->satuan,
                    substr((string) $tarif->berlaku_mulai, 0, 10),
                    $tarif->berlaku_sampai ? substr((string) $tarif->berlaku_sampai, 0, 10) : null,
                    $tarif->id, 'status',
                );
            }

            $tarif->forceFill([
                'is_active' => $status === StatusTarifFarmasi::Aktif,
                'diarsipkan_at' => $status === StatusTarifFarmasi::Diarsipkan ? now() : null,
            ])->save();

            $aksi = match ($status) {
                StatusTarifFarmasi::Aktif => 'diaktifkan',
                StatusTarifFarmasi::Nonaktif => 'dinonaktifkan',
                StatusTarifFarmasi::Diarsipkan => 'diarsipkan',
            };
            $this->history->execute($tarif, $aksi, $userId, [
                ['field' => 'status', 'label' => 'Status', 'dari' => $lama, 'ke' => $status->value],
            ]);

            return [$tarif, $aksi];
        });

        if ($aksi !== null) {
            $this->setelahSimpan($tarif, $aksi, $userId);
        }

        return $tarif->load('product:id,name,kode_lokal');
    }

    /** @param array<string, mixed> $attrs */
    private function cekBentrok(array $attrs, ?int $exceptId): void
    {
        $penjamin = $attrs['penjamin'] instanceof Penjamin ? $attrs['penjamin'] : Penjamin::from($attrs['penjamin']);
        $this->overlap->execute(
            (int) $attrs['drug_product_id'], $penjamin, $attrs['satuan'],
            $attrs['berlaku_mulai'], $attrs['berlaku_sampai'], $exceptId,
        );
    }

    private function setelahSimpan(DrugPrice $tarif, string $aksi, ?int $userId): void
    {
        // Tidak memicu TarifObatChanged: listener-nya (endpoint lama) juga menulis audit, jadi tercatat dua kali.
        AuditLogService::record($userId, 'farmasi.tarif.'.$aksi, 'Tarif obat '.$aksi, null,
            ['id' => $tarif->id, 'produkId' => (int) $tarif->drug_product_id, 'penjamin' => $tarif->penjamin->value], $tarif);
    }
}
