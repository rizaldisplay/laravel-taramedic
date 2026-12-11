<?php

namespace App\Http\Resources\Poli;

use App\Enums\Visit\VisitStatus;
use App\Models\Visit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Baris worklist poli rawat jalan. Data pasien seperlunya untuk memanggil &
 * mengenali pasien (nama, No. RM, jenis kelamin, usia); tanpa NIK/No. HP/alamat.
 *
 * @mixin Visit
 */
class PoliVisitResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $status = $this->statusPoli();
        $patient = $this->patient;
        $apt = $this->relationLoaded('appointment') ? $this->appointment : null;

        return [
            'id' => $this->id,
            'nomorAntrean' => $this->nomorAntrean(),
            'nomorKunjungan' => $this->nomor_kunjungan,
            'pasien' => $patient ? [
                'id' => $patient->id,
                'nama' => $patient->nama_lengkap,
                'nomorRM' => $patient->nomor_rm,
                'jenisKelamin' => match ($patient->jenis_kelamin?->value) {
                    'Laki-laki' => 'L',
                    'Perempuan' => 'P',
                    default => null,
                },
                'usia' => self::usia($patient->tanggal_lahir),
            ] : null,
            'penjamin' => $this->penjamin?->value,
            'prioritas' => $this->prioritas?->value,
            'caraMasuk' => $this->cara_masuk?->value,
            'poli' => $this->poli ? ['id' => $this->poli->id, 'nama' => $this->poli->name] : null,
            'dokter' => $this->doctor ? ['id' => $this->doctor->id, 'nama' => $this->doctor->displayName()] : null,
            'ruang' => $this->location ? ['id' => $this->location->id, 'nama' => $this->location->name] : null,
            'status' => $status->value,
            'statusLabel' => $status->label(),
            'statusFhir' => $status->fhir(),
            'bisaDipanggil' => $status->callable() && $this->visit_date->isToday(),
            'statusBerikutnya' => array_map(fn (VisitStatus $s) => ['value' => $s->value, 'label' => $s->label()], $status->next()),
            'jumlahPanggil' => (int) $this->call_count,
            'waktuDaftar' => $this->registered_at?->format('H:i'),
            'waktuPanggil' => $this->called_at?->format('H:i'),
            'waktuMulai' => $this->served_at?->format('H:i'),
            'waktuSelesai' => $this->finished_at?->format('H:i'),
            'menitTunggu' => $this->menitTunggu($status),
            'jadwal' => $apt ? ['kode' => $apt->kode, 'jam' => $apt->jamMulai()] : null,
            'alasanBatal' => $this->alasan_batal,
        ];
    }

    /** Lama menunggu sejak daftar sampai mulai dilayani (atau sampai sekarang bila masih antre). */
    private function menitTunggu(VisitStatus $status): ?int
    {
        $sampai = $this->served_at ?? (in_array($status->value, VisitStatus::antre(), true) && $this->visit_date->isToday() ? now() : null);

        return $sampai && $this->registered_at ? max(0, (int) $this->registered_at->diffInMinutes($sampai)) : null;
    }

    private static function usia($lahir): ?string
    {
        if (! $lahir) {
            return null;
        }
        $diff = $lahir->diff(now());

        return $diff->y >= 1 ? "{$diff->y} th" : ($diff->m >= 1 ? "{$diff->m} bl" : "{$diff->d} hr");
    }
}
