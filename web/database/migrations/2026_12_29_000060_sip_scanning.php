<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SIP scanning: the caller's User-Agent header is kept on the call record, and
 * a new alert rule (on by default) bans an address that makes calls that are
 * refused because it isn't a customer: 3 in 15 minutes, for 7 days.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cdrs', fn (Blueprint $table) => $table->string('user_agent', 255)->nullable());
        DB::table('alert_rules')->insertOrIgnore([
            'type' => 'sip_scanning', 'enabled' => true, 'params' => json_encode(['count' => 3, 'minutes' => 15, 'ban_days' => 7]),
            'auto_suspend' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('alert_rules')->where('type', 'sip_scanning')->delete();
        Schema::table('cdrs', fn (Blueprint $table) => $table->dropColumn('user_agent'));
    }
};
