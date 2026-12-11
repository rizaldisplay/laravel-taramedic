<?php

namespace App\Services;

use App\Models\Poli;
use App\Support\YouTubePlaylistUrl;
use Illuminate\Support\Collection;

/**
 * Konfigurasi layar TV antrean per unit layanan (halaman Layar Antrean di
 * frontend Next.js). Disimpan di tabel settings, satu baris per unit.
 *
 * Panel kanan layar (`contentPanel`) bisa berisi jadwal dokter hari ini,
 * playlist YouTube (seperti video layar NAVA), atau tidak ada.
 */
class QueueDisplayConfigService
{
    public const UNIT_ALL = 'all';

    public const PANEL_DOCTOR_SCHEDULE = 'doctor_schedule';

    public const PANEL_YOUTUBE = 'youtube';

    public const PANEL_NONE = 'none';

    public const PANELS = [self::PANEL_DOCTOR_SCHEDULE, self::PANEL_YOUTUBE, self::PANEL_NONE];

    private const UNIT_POLI_PREFIX = 'poli-';

    private const KEY_PREFIX = 'queue_display_config:';

    private const GROUP = 'queue_display';

    /** @var array<string, string|bool|int|null> */
    public const DEFAULTS = [
        'displayMode' => 'tv',
        'autoFullScreen' => false,
        'showAudioReminder' => true,
        'contentPanel' => self::PANEL_DOCTOR_SCHEDULE,
        'youtubeUrl' => null,
        'videoMuted' => false,
        'videoVolume' => 25,
        'videoDuckVolume' => 4,
    ];

    public function __construct(private SettingsService $settings) {}

    /**
     * Unit yang bisa dipilih: "Semua Unit" + unit/poli aktif.
     *
     * @return Collection<int, array{value: string, label: string}>
     */
    public function units(): Collection
    {
        $polis = Poli::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Poli $poli): array => ['value' => $this->unitValue($poli), 'label' => $poli->name]);

        return collect([['value' => self::UNIT_ALL, 'label' => 'Semua Unit']])->concat($polis)->values();
    }

    public function isValidUnit(string $unit): bool
    {
        return $this->units()->contains('value', $unit);
    }

    public function unitLabel(string $unit): string
    {
        return $this->units()->firstWhere('value', $unit)['label'] ?? 'Semua Unit';
    }

    /**
     * @return array<string, string|bool|int|null>
     */
    public function get(string $unit): array
    {
        $stored = $this->settings->get(self::KEY_PREFIX.$unit, []);
        $stored = is_array($stored) ? $stored : [];

        // Konfigurasi lama hanya punya showDoctorSchedule (true/false).
        if (! isset($stored['contentPanel']) && array_key_exists('showDoctorSchedule', $stored)) {
            $stored['contentPanel'] = $stored['showDoctorSchedule'] ? self::PANEL_DOCTOR_SCHEDULE : self::PANEL_NONE;
        }

        $config = [...self::DEFAULTS, ...array_intersect_key($stored, self::DEFAULTS)];

        // Playlist kosong/rusak: jangan tampilkan panel video kosong di TV.
        if ($config['contentPanel'] === self::PANEL_YOUTUBE && YouTubePlaylistUrl::normalizePlaylist($config['youtubeUrl']) === null) {
            $config['contentPanel'] = self::PANEL_DOCTOR_SCHEDULE;
        }

        return [
            'unitId' => $unit,
            ...$config,
            // Kompatibilitas klien lama.
            'showDoctorSchedule' => $config['contentPanel'] === self::PANEL_DOCTOR_SCHEDULE,
        ];
    }

    /**
     * @param  array<string, mixed>  $data  sudah divalidasi controller
     * @return array<string, string|bool|int|null>
     */
    public function save(string $unit, array $data): array
    {
        $panel = in_array($data['contentPanel'], self::PANELS, true) ? $data['contentPanel'] : self::PANEL_DOCTOR_SCHEDULE;
        $volume = (int) $data['videoVolume'];

        $config = [
            'displayMode' => $data['displayMode'] === 'preview' ? 'preview' : 'tv',
            'autoFullScreen' => (bool) $data['autoFullScreen'],
            'showAudioReminder' => (bool) $data['showAudioReminder'],
            'contentPanel' => $panel,
            // URL disimpan walau panel lain dipilih, agar tidak perlu diisi ulang.
            'youtubeUrl' => YouTubePlaylistUrl::normalizePlaylist($data['youtubeUrl'] ?? null),
            'videoMuted' => (bool) $data['videoMuted'],
            'videoVolume' => $volume,
            'videoDuckVolume' => min((int) $data['videoDuckVolume'], $volume),
        ];

        $this->settings->set(self::KEY_PREFIX.$unit, $config, self::GROUP);

        return $this->get($unit);
    }

    private function unitValue(Poli $poli): string
    {
        return self::UNIT_POLI_PREFIX.$poli->id;
    }

    /** "poli-3" untuk loket milik poli 3; null untuk loket tanpa unit. */
    public static function unitForPoliId(?int $poliId): ?string
    {
        return $poliId ? self::UNIT_POLI_PREFIX.$poliId : null;
    }

    /** Kebalikan unitForPoliId(); null untuk "all" atau nilai tidak dikenal. */
    public static function poliIdFromUnit(string $unit): ?int
    {
        if (! str_starts_with($unit, self::UNIT_POLI_PREFIX)) {
            return null;
        }

        $id = substr($unit, strlen(self::UNIT_POLI_PREFIX));

        return ctype_digit($id) ? (int) $id : null;
    }
}
