<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Settings → Reports: a report is either a call records CSV (as before) or a
 * summary: the period's traffic, top customers, carriers and destinations,
 * errors, signs of abuse, carrier quality, revenue and alerts, with an
 * optional AI analysis, emailed as HTML. options: {sections: [...], ai: provider|null}.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('report_schedules', function (Blueprint $table) {
            $table->string('kind', 16)->default('calls')->after('name');
            $table->jsonb('options')->nullable()->after('filters');
        });
    }

    public function down(): void
    {
        Schema::table('report_schedules', fn (Blueprint $table) => $table->dropColumn(['kind', 'options']));
    }
};
