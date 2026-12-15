<?php

namespace App\Services\Penjamin;

use App\Enums\Tarif\Penjamin as JenisTarif;
use App\Models\Payer;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;

/**
 * Master penjamin: daftar penjamin klinik (BPJS, asuransi rekanan, umum, perusahaan) yang masing-masing
 * memakai salah satu jenis tarif internal (`App\Enums\Tarif\Penjamin`: umum/bpjs/asuransi).
 * Minimal satu penjamin aktif per jenis tarif harus tetap ada.
 */
class MasterPenjaminService
{
    public function list(string $q, ?string $status, ?string $jenisTarif, int $page, int $perPage): LengthAwarePaginator
    {
        $like = '%'.addcslashes($q, '%_\\').'%';

        return Payer::query()
            ->with('pengubah:id,name')
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('kode', 'like', $like)->orWhere('nama', 'like', $like)->orWhere('deskripsi', 'like', $like)))
            ->when($status, fn ($w) => $w->where('is_active', $status === 'aktif'))
            ->when($jenisTarif, fn ($w) => $w->where('jenis_tarif', $jenisTarif))
            ->orderBy('nama')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /** @return array{total: int, aktif: int, nonaktif: int} */
    public function ringkasan(): array
    {
        $total = Payer::count();
        $aktif = Payer::where('is_active', true)->count();

        return ['total' => $total, 'aktif' => $aktif, 'nonaktif' => $total - $aktif];
    }

    /** @return list<array{value: string, label: string}> */
    public static function opsiJenisTarif(): array
    {
        return array_map(fn (JenisTarif $j): array => ['value' => $j->value, 'label' => $j->label()], JenisTarif::cases());
    }

    /** @param  array{kode?: string, nama: string, deskripsi: ?string, jenis_tarif: string}  $data */
    public function simpan(?Payer $payer, array $data, User $aktor): Payer
    {
        $baru = $payer === null;
        $payer ??= new Payer(['is_active' => true]);
        if (! $baru) {
            unset($data['kode']); // kode = identitas, tidak bisa diubah
            if ($payer->is_active && $payer->jenis_tarif->value !== $data['jenis_tarif']) {
                $this->pastikanMasihAdaAktif($payer, 'jenis_tarif');
            }
        }

        $payer->fill([...$data, 'updated_by' => $aktor->id]);
        $berubah = array_keys($payer->getDirty());
        $payer->save();

        AuditLogService::record($aktor->id, $baru ? 'payer.create' : 'payer.update', ($baru ? 'Penjamin ditambahkan: ' : 'Penjamin diubah: ').$payer->nama, null, [
            'payer_id' => $payer->id, 'berubah' => array_values(array_diff($berubah, ['updated_by', 'updated_at'])),
        ]);

        return $payer->load('pengubah:id,name');
    }

    public function ubahStatus(Payer $payer, bool $aktif, User $aktor): Payer
    {
        if ($payer->is_active === $aktif) {
            return $payer->load('pengubah:id,name');
        }
        if (! $aktif) {
            $this->pastikanMasihAdaAktif($payer, 'aktif');
        }
        $payer->update(['is_active' => $aktif, 'updated_by' => $aktor->id]);

        AuditLogService::record($aktor->id, $aktif ? 'payer.activate' : 'payer.deactivate', ($aktif ? 'Penjamin diaktifkan: ' : 'Penjamin dinonaktifkan: ').$payer->nama, null, [
            'payer_id' => $payer->id,
        ]);

        return $payer->load('pengubah:id,name');
    }

    public function hapus(Payer $payer, User $aktor): void
    {
        if ($payer->is_active) {
            $this->pastikanMasihAdaAktif($payer, 'payer');
        }
        $payer->delete();

        AuditLogService::record($aktor->id, 'payer.delete', 'Penjamin dihapus: '.$payer->nama, null, ['payer_id' => $payer->id, 'kode' => $payer->kode]);
    }

    public function format(Payer $p): array
    {
        return [
            'id' => $p->id,
            'kode' => $p->kode,
            'nama' => $p->nama,
            'deskripsi' => $p->deskripsi,
            'jenisTarif' => $p->jenis_tarif->value,
            'jenisTarifLabel' => $p->jenis_tarif->label(),
            'status' => $p->is_active ? 'aktif' : 'nonaktif',
            'diperbaruiOleh' => $p->pengubah?->name,
            'diperbaruiAt' => $p->updated_at?->toIso8601String(),
        ];
    }

    /** Pendaftaran & tarif butuh minimal satu penjamin aktif untuk setiap jenis tarif. */
    private function pastikanMasihAdaAktif(Payer $payer, string $field): void
    {
        $lain = Payer::query()->where('is_active', true)->where('jenis_tarif', $payer->jenis_tarif)->whereKeyNot($payer->id)->exists();
        if (! $lain) {
            throw ValidationException::withMessages([
                $field => "{$payer->nama} adalah satu-satunya penjamin aktif untuk tarif {$payer->jenis_tarif->label()}. Tambahkan atau aktifkan penjamin lain dengan jenis tarif yang sama terlebih dahulu.",
            ]);
        }
    }
}
