<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RefreshToken;
use App\Models\TrustedDevice;
use App\Services\AuditLogService;
use Illuminate\Http\Request;

class DeviceController extends Controller
{
    /**
     * Tampilkan semua perangkat terhubung milik user aktif
     */
    public function index()
    {
        $devices = TrustedDevice::where('user_id', auth('api')->id())
            ->orderBy('last_active_at', 'desc')
            ->get();

        return response()->json([
            'status' => true,
            'data' => $devices,
        ]);
    }

    /**
     * Putuskan akses (Revoke) pada perangkat tertentu
     */
    public function revoke(Request $request, $deviceId)
    {
        $device = TrustedDevice::where('user_id', auth('api')->id())
            ->where('id', $deviceId)
            ->first();

        if (! $device) {
            return response()->json([
                'status' => false,
                'message' => 'Perangkat tidak ditemukan',
            ], 404);
        }

        // Keluarkan perangkat (sesi berakhir). Pemblokiran perangkat hanya lewat admin
        // (Manajemen Perangkat Pegawai), agar pengguna tidak mengunci perangkatnya sendiri.
        RefreshToken::where('user_id', auth('api')->id())
            ->where('device_id', $device->device_id)
            ->update(['is_revoked' => true]);

        AuditLogService::record(
            auth('api')->id(),
            'device.session.end',
            "Sesi perangkat '{$device->device_name}' diakhiri oleh pemiliknya",
            $request
        );

        return response()->json([
            'status' => true,
            'message' => 'Akses perangkat berhasil dicabut',
        ]);
    }
}
