<?php

namespace App\Http\Controllers\Api\Pengaturan;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pengaturan\SimpanMetodePembayaranRequest;
use App\Services\Pengaturan\MetodePembayaranService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Pengaturan > Metode Pembayaran. Baca: pengelola + kasir; ubah: Superadmin/Admin Sistem. */
class MetodePembayaranController extends Controller
{
    public function __construct(private readonly MetodePembayaranService $service) {}

    /** GET /pengaturan/metode-pembayaran */
    public function show(Request $request): JsonResponse
    {
        Gate::authorize('payment-methods.view');

        return response()->json(['data' => $this->payload($this->service->konfigurasi(), $request)]);
    }

    /** POST /pengaturan/metode-pembayaran (multipart) */
    public function update(SimpanMetodePembayaranRequest $request): JsonResponse
    {
        $cfg = $this->service->simpan($request->toData(), $request->gambar(), $request->hapusGambar(), $request->user());

        return response()->json(['message' => 'Pengaturan metode pembayaran berhasil disimpan.', 'data' => $this->payload($cfg, $request)]);
    }

    /** GET /pengaturan/metode-pembayaran/qris?v=&signature= (hanya URL bertanda tangan) */
    public function gambar(): StreamedResponse
    {
        $gambar = $this->service->gambar();
        abort_if($gambar === null, 404);

        $stream = Storage::disk($this->service->disk())->readStream($gambar['path']);
        abort_unless(is_resource($stream), 404);

        return new StreamedResponse(function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $gambar['mime'],
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    private function payload(array $cfg, Request $request): array
    {
        $t = $cfg['transfer_bank'];
        $d = $cfg['debit_edc'];
        $q = $cfg['qris'];

        return [
            'transferBank' => [
                'aktif' => (bool) $t['aktif'], 'namaMetode' => $t['nama_metode'], 'namaBank' => $t['nama_bank'],
                'namaPemilikRekening' => $t['nama_pemilik'], 'nomorRekening' => $t['nomor_rekening'], 'petunjuk' => $t['petunjuk'],
            ],
            'debitEdc' => [
                'aktif' => (bool) $d['aktif'], 'namaMetode' => $d['nama_metode'], 'namaMerchant' => $d['nama_merchant'],
                'idTerminal' => $d['id_terminal'], 'petunjuk' => $d['petunjuk'],
            ],
            'qris' => [
                'aktif' => (bool) $q['aktif'], 'namaMetode' => $q['nama_metode'], 'namaMerchant' => $q['nama_merchant'],
                'idMerchant' => $q['id_merchant'], 'petunjuk' => $q['petunjuk'],
                'gambarUrl' => $this->service->gambarUrl($q), 'namaFile' => $q['gambar_nama'],
            ],
            'diperbaruiAt' => $cfg['updated_at'],
            'bisaKelola' => $request->user()?->can('payment-methods.manage') ?? false,
        ];
    }
}
