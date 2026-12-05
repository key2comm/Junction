<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Alerts for calls the switch refused (AlertEngine): 403 destination_not_allowed
 * and 503 no_sell_rate, per customer. On by default: any refused call in 15
 * minutes opens an alert (emailed once; it resolves when they stop).
 */
return new class extends Migration
{
    private const RULES = [
        'destination_not_allowed' => ['minutes' => 15, 'count' => 1],
        'no_sell_rate' => ['minutes' => 15, 'count' => 1],
    ];

    public function up(): void
    {
        foreach (self::RULES as $type => $params) {
            DB::table('alert_rules')->insertOrIgnore([
                'type' => $type, 'enabled' => true, 'params' => json_encode((object) $params),
                'auto_suspend' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('alert_rules')->whereIn('type', array_keys(self::RULES))->delete();
        DB::table('alerts')->whereIn('type', array_keys(self::RULES))->delete();
    }
};
