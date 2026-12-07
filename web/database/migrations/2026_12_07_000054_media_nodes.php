<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Media nodes (more FreeSWITCH servers behind the main server's Kamailio):
 * the files they keep the same as the main server's (vendor gateways,
 * STIR/SHAKEN), and the "Media node down" server health alert rule.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_node_files', function (Blueprint $table) {
            // "gateway/<name>.xml", "stir/<file>"
            $table->string('name')->primary();
            $table->text('content');
            $table->timestamp('updated_at')->useCurrent();
        });

        DB::table('alert_rules')->insertOrIgnore([
            'type' => 'node_down', 'enabled' => true, 'params' => json_encode(['minutes' => 2]),
            'auto_suspend' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS softswitch_node_files()');
        Schema::dropIfExists('media_node_files');
        DB::table('alert_rules')->where('type', 'node_down')->delete();
        DB::table('alerts')->where('type', 'node_down')->delete();
    }
};
