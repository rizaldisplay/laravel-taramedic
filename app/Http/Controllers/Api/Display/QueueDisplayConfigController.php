<?php

namespace App\Http\Controllers\Api\Display;

use App\Actions\Display\GetTodayDoctorSchedule;
use App\Actions\Display\GetUnitDisplayBoard;
use App\Http\Controllers\Controller;
use App\Services\QueueDisplayConfigService;
use App\Support\YouTubePlaylistUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class QueueDisplayConfigController extends Controller
{
    public function __construct(private QueueDisplayConfigService $configs) {}

    /** Daftar unit untuk dropdown halaman pengaturan (perlu login). */
    public function units(): JsonResponse
    {
        return response()->json(['data' => $this->configs->units()]);
    }

    /**
     * Konfigurasi satu unit. Publik karena dibaca layar TV yang tidak login;
     * isinya hanya preferensi tampilan, tanpa data pasien.
     */
    public function show(Request $request): JsonResponse
    {
        $unit = (string) $request->query('unit', QueueDisplayConfigService::UNIT_ALL);

        if (! $this->configs->isValidUnit($unit)) {
            $unit = QueueDisplayConfigService::UNIT_ALL;
        }

        return response()->json(['data' => [
            ...$this->configs->get($unit),
            'unitLabel' => $this->configs->unitLabel($unit),
        ]]);
    }

    /**
     * Keadaan layar monitor satu unit (publik, dibaca layar TV saat dibuka &
     * secara berkala). Hanya nomor tiket, layanan, dan loket.
     */
    public function board(Request $request, GetUnitDisplayBoard $board): JsonResponse
    {
        $unit = (string) $request->query('unit', QueueDisplayConfigService::UNIT_ALL);

        if (! $this->configs->isValidUnit($unit)) {
            $unit = QueueDisplayConfigService::UNIT_ALL;
        }

        return response()->json(['data' => [
            'unitId' => $unit,
            ...$board->handle(QueueDisplayConfigService::poliIdFromUnit($unit)),
        ]]);
    }

    /**
     * Jadwal praktik dokter hari ini untuk panel kanan layar TV (publik).
     * Hanya nama bergelar, spesialisasi, poli, dan jam praktik: informasi
     * yang memang dipajang di klinik. Tanpa data pasien.
     */
    public function doctorSchedule(Request $request, GetTodayDoctorSchedule $schedule): JsonResponse
    {
        $unit = (string) $request->query('unit', QueueDisplayConfigService::UNIT_ALL);

        if (! $this->configs->isValidUnit($unit)) {
            $unit = QueueDisplayConfigService::UNIT_ALL;
        }

        return response()->json([
            'unitId' => $unit,
            ...$schedule->handle(QueueDisplayConfigService::poliIdFromUnit($unit)),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'unitId' => ['required', 'string', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! is_string($value) || ! $this->configs->isValidUnit($value)) {
                    $fail('Unit layanan tidak dikenal.');
                }
            }],
            'displayMode' => ['required', Rule::in(['tv', 'preview'])],
            'autoFullScreen' => ['required', 'boolean'],
            'showAudioReminder' => ['required', 'boolean'],
            'contentPanel' => ['required', Rule::in(QueueDisplayConfigService::PANELS)],
            'youtubeUrl' => [
                Rule::requiredIf($request->input('contentPanel') === QueueDisplayConfigService::PANEL_YOUTUBE),
                'nullable', 'string', 'max:500',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (filled($value) && YouTubePlaylistUrl::normalizePlaylist(is_string($value) ? $value : null) === null) {
                        $fail('Masukkan URL playlist YouTube yang valid (harus mengandung parameter list=).');
                    }
                },
            ],
            'videoMuted' => ['required', 'boolean'],
            'videoVolume' => ['required', 'integer', 'between:0,100'],
            'videoDuckVolume' => ['required', 'integer', 'between:0,100', 'lte:videoVolume'],
        ], [
            'youtubeUrl.required' => 'URL playlist YouTube wajib diisi untuk panel YouTube.',
            'videoDuckVolume.lte' => 'Volume saat panggilan tidak boleh lebih besar dari volume normal.',
        ]);

        $config = $this->configs->save($data['unitId'], $data);

        return response()->json([
            'message' => 'Konfigurasi layar tersimpan.',
            'data' => [...$config, 'unitLabel' => $this->configs->unitLabel($data['unitId'])],
        ]);
    }
}
