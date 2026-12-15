<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
        {
            // Data lama (pra multi-user) diwariskan ke user yang memiliki perangkatnya,
            // agar riwayat deteksi & capture tidak hilang setelah isolasi per user.
            $owners = DB::table('devices')->whereNotNull('user_id')->pluck('user_id', 'id');
            foreach ($owners as $deviceId => $userId) {
                DB::table('detections')->where('device_id', $deviceId)->whereNull('user_id')->update(['user_id' => $userId]);
                DB::table('capture_requests')->where('device_id', $deviceId)->whereNull('user_id')->update(['user_id' => $userId]);
            }
        }

    public function down(): void
    {
        // Tidak ada rollback yang aman tanpa riwayat nilai lama.
    }
};