<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Settings → Alert channels: alerts posted to Slack, Microsoft Teams or any
 * webhook, besides the email (App\Services\AlertNotifier). url and secret
 * are stored encrypted; status is the last delivery or test.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alert_channels', function (Blueprint $table) {
            $table->id();
            $table->string('name', 64);
            $table->string('type', 16); // slack, teams, webhook
            $table->text('url');
            $table->text('secret')->nullable(); // webhook: HMAC signing secret
            $table->boolean('enabled')->default(true);
            $table->string('min_severity', 16)->default('warning'); // warning: all alerts; critical: critical only
            $table->boolean('notify_resolved')->default(true);
            $table->jsonb('status')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alert_channels');
    }
};
