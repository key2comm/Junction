<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The "SIP edge (Kamailio) down" server health alert rule, on by default. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('alert_rules')->insertOrIgnore([
            'type' => 'edge_down', 'enabled' => true, 'params' => json_encode(['minutes' => 2]),
            'auto_suspend' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('alert_rules')->where('type', 'edge_down')->delete();
        DB::table('alerts')->where('type', 'edge_down')->delete();
    }
};
