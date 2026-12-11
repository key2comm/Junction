<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bi-directional carrier lines: one limit on a carrier's calls in (its DIDs)
 * and out (calls we send it) together, for carriers with a single two-way
 * trunk (e.g. 100 lines, used 60 in + 40 out). Kept on the carrier's routing
 * record next to max_inbound / max_channels, which still apply on their own.
 *
 *   trunks.max_total        calls in + out at once (null: no combined limit)
 *   trunks.inbound_reserve  lines kept free for calls in: calls out move to
 *                           the next carrier once only this many are left
 *                           (calls in can't be sent anywhere else)
 *   carrier_overflows       when FreeSWITCH last found a carrier's lines full,
 *                           per direction: read by the carrier_lines_full alert
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trunks', function (Blueprint $table) {
            $table->integer('max_total')->nullable()->after('max_inbound');
            $table->unsignedInteger('inbound_reserve')->default(0)->after('max_total');
        });

        Schema::create('carrier_overflows', function (Blueprint $table) {
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('direction', 3); // out: calls moved to other carriers; in: calls refused
            $table->integer('calls');        // calls up at the time
            $table->integer('max_total');
            $table->timestampTz('last_at');
            $table->primary(['account_id', 'direction']);
        });

        DB::table('alert_rules')->insertOrIgnore([
            'type' => 'carrier_lines_full', 'enabled' => true, 'params' => json_encode(['minutes' => 10]),
            'auto_suspend' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('alerts')->where('type', 'carrier_lines_full')->delete();
        DB::table('alert_rules')->where('type', 'carrier_lines_full')->delete();
        DB::statement('DROP FUNCTION IF EXISTS softswitch_carrier_full(bigint, text, integer)');
        Schema::dropIfExists('carrier_overflows');
        DB::statement('DROP FUNCTION IF EXISTS softswitch_carrier_lines(bigint[])');
        DB::statement('DROP FUNCTION IF EXISTS softswitch_carrier_total(bigint)');
        Schema::table('trunks', function (Blueprint $table) {
            $table->dropColumn(['max_total', 'inbound_reserve']);
        });
    }
};
