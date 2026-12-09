<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Burstable lines (customers): extra concurrent calls on top of Max concurrent
 * calls (max_channels), for customers who pay for room to burst. 0 means no
 * extra lines (never "unlimited"); with no Max concurrent calls the customer
 * has no limit and burstable lines don't apply. softswitch_account_lines()
 * gives the total the switch enforces, counting calls in (on the customer's
 * DIDs) and out together.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->unsignedInteger('burst_channels')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn('burst_channels');
        });
    }
};
