<?php

namespace App\Actions\Registrasi\Pasien;

use App\Models\Patient;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

final class SearchPatients
{
    /**
     * Cari berdasarkan nama, No. RM, NIK/paspor, atau No. HP (tidak peka huruf besar/kecil),
     * dengan filter status & jenis kelamin. Tanpa kata kunci: pasien terbaru dulu.
     *
     * @param  array{status?: ?string, jenisKelamin?: ?string, satusehat?: ?string, usia?: ?string, urut?: ?string}  $filters
     */
    public function execute(string $term, int $page, int $perPage, array $filters = []): LengthAwarePaginator
    {
        $query = $this->filtered($filters)->with('latestVisit.poli');

        if ($term !== '') {
            // Escape karakter wildcard LIKE agar "%" atau "_" dicari apa adanya.
            $like = addcslashes(mb_strtolower($term), '%_\\');
            $upper = strtoupper(addcslashes($term, '%_\\'));

            $query->where(function (Builder $q) use ($like, $upper) {
                // LOWER(...) agar sama di PostgreSQL (LIKE peka huruf) dan SQLite.
                $q->whereRaw('LOWER(nama_lengkap) LIKE ?', ["%{$like}%"])
                    ->orWhere('nomor_rm', 'like', "{$upper}%")
                    ->orWhere('nik', 'like', "{$like}%")
                    ->orWhere('nomor_paspor', 'like', "{$upper}%")
                    ->orWhere('nomor_hp', 'like', "{$like}%");
            });
        }

        $urut = $filters['urut'] ?? ($term === '' ? 'terbaru' : 'nama');

        match ($urut) {
            'nama' => $query->orderBy('nama_lengkap')->orderBy('id'),
            'nama_desc' => $query->orderByDesc('nama_lengkap')->orderByDesc('id'),
            'no_rm' => $query->orderBy('nomor_rm'),
            'terlama' => $query->orderBy('id'),
            default => $query->orderByDesc('id'),
        };

        return $query->paginate($perPage, ['*'], 'page', $page);
    }

    /**
     * Ringkasan untuk kartu di atas daftar pasien (seluruh data, tanpa filter).
     *
     * @return array{total: int, aktif: int, tidakAktif: int, belumBerkunjung: int, baruBulanIni: int, terhubungSatuSehat: int}
     */
    public function summary(): array
    {
        $total = Patient::query()->count();
        $aktif = Patient::query()->where('is_active', true)->count();

        return [
            'total' => $total,
            'aktif' => $aktif,
            'tidakAktif' => $total - $aktif,
            'belumBerkunjung' => Patient::query()->whereDoesntHave('visits')->count(),
            'baruBulanIni' => Patient::query()->where('created_at', '>=', now()->startOfMonth())->count(),
            'terhubungSatuSehat' => Patient::query()->whereNotNull('ihs_number')->count(),
        ];
    }

    /**
     * Kelompok usia: anak < 18, dewasa 18–59, lansia >= 60 tahun (dihitung dari tanggal lahir).
     *
     * @param  array{status?: ?string, jenisKelamin?: ?string, satusehat?: ?string, usia?: ?string}  $filters
     * @return Builder<Patient>
     */
    private function filtered(array $filters): Builder
    {
        $today = now()->startOfDay();

        return Patient::query()
            ->when($filters['status'] ?? null, fn (Builder $q, string $status) => $q->where('is_active', $status === 'aktif'))
            ->when($filters['jenisKelamin'] ?? null, fn (Builder $q, string $jk) => $q->where('jenis_kelamin', $jk))
            ->when($filters['satusehat'] ?? null, fn (Builder $q, string $s) => $s === 'terhubung'
                ? $q->whereNotNull('ihs_number')
                : $q->whereNull('ihs_number'))
            ->when($filters['usia'] ?? null, fn (Builder $q, string $usia) => match ($usia) {
                'anak' => $q->where('tanggal_lahir', '>', $today->copy()->subYears(18)->toDateString()),
                'lansia' => $q->where('tanggal_lahir', '<=', $today->copy()->subYears(60)->toDateString()),
                default => $q->where('tanggal_lahir', '<=', $today->copy()->subYears(18)->toDateString())
                    ->where('tanggal_lahir', '>', $today->copy()->subYears(60)->toDateString()),
            });
    }
}
