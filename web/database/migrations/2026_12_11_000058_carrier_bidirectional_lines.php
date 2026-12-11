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
 *   trunks.max_total         calls in + out at once (null: no combined limit)
 *   trunks.divert_at_pct     when this share of the lines is in use (85%), new
 *                            calls out are diverted to other carriers, even at
 *                            a loss, so callers on its DIDs don't get busy...
 *   trunks.resume_below_pct  ...until fewer than this share are in use (50%)
 *   carrier_overflows        per carrier: 'out' while calls out are diverted
 *                            (active), 'in' when calls in were last refused;
 *                            read by the carrier_lines_full alert
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trunks', function (Blueprint $table) {
            $table->integer('max_total')->nullable()->after('max_inbound');
            $table->unsignedSmallInteger('divert_at_pct')->default(85)->after('max_total');
            $table->unsignedSmallInteger('resume_below_pct')->default(50)->after('divert_at_pct');
        });

        Schema::create('carrier_overflows', function (Blueprint $table) {
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('direction', 3); // out: calls out diverted; in: calls in refused
            $table->boolean('active')->default(true); // out: still diverting
            $table->integer('calls');        // calls up when it last changed
            $table->integer('max_total');
            $table->timestampTz('started_at');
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
        DB::statement('DROP FUNCTION IF EXISTS softswitch_carrier_normal(bigint, integer)');
        Schema::dropIfExists('carrier_overflows');
        DB::statement('DROP FUNCTION IF EXISTS softswitch_carrier_lines(bigint[])');
        DB::statement('DROP FUNCTION IF EXISTS softswitch_carrier_total(bigint)');
        DB::statement('DROP FUNCTION IF EXISTS softswitch_overflow_route(bigint, text, bigint[], timestamptz)');
        Schema::table('trunks', function (Blueprint $table) {
            $table->dropColumn(['max_total', 'divert_at_pct', 'resume_below_pct']);
        });
    }
};
