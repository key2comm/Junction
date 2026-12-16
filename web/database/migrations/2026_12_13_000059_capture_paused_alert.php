<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Alert when the SIP capture pauses itself because the disk is nearly full (SystemHealth); on by default. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('alert_rules')->insertOrIgnore([
            'type' => 'capture_paused', 'enabled' => true, 'params' => json_encode((object) []),
            'auto_suspend' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('alert_rules')->where('type', 'capture_paused')->delete();
    }
};
