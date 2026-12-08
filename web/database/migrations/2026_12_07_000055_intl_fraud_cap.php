<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * International fraud cap (customers): at most N calls, and/or at most this
 * much spend, per hour to numbers outside Canada/USA. softswitch_route()
 * enforces it from intl_cap_calls (one row per international call it routed
 * for a capped account; rows older than an hour are dropped), and the
 * "International cap reached" fraud alert reports the calls it refused.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->unsignedInteger('intl_max_calls_hour')->nullable();
            $table->decimal('intl_max_spend_hour', 14, 4)->nullable();
        });

        Schema::create('intl_cap_calls', function (Blueprint $table) {
            $table->uuid('uuid')->primary();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->timestampTz('started_at');
            // While the call is up: its cost so far is connect_fee + rate × elapsed (up to max_duration).
            $table->decimal('connect_fee', 12, 6)->default(0);
            $table->decimal('rate', 12, 6)->default(0);
            $table->integer('max_duration');
            // Its sell cost once the CDR is in (0 when unanswered).
            $table->decimal('spent', 14, 6)->nullable();
            $table->index(['account_id', 'started_at']);
        });

        DB::table('alert_rules')->insertOrIgnore([
            'type' => 'intl_cap_reached', 'enabled' => true, 'params' => json_encode(['minutes' => 15, 'count' => 1]),
            'auto_suspend' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('intl_cap_calls');
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn(['intl_max_calls_hour', 'intl_max_spend_hour']);
        });
        DB::table('alert_rules')->where('type', 'intl_cap_reached')->delete();
        DB::table('alerts')->where('type', 'intl_cap_reached')->delete();
    }
};
