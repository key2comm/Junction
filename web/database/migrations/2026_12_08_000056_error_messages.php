<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Settings → Error messages: what a caller hears when a call to one of our
 * DIDs is refused, before the SIP error (App\Models\ErrorMessage). No row: the
 * built-in message. softswitch_error_message() (database/sql) reads it for
 * FreeSWITCH.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('error_messages', function (Blueprint $table) {
            $table->string('reason', 40)->primary();
            // builtin | custom (the uploaded WAV in `file`) | off (the SIP error only)
            $table->string('mode', 10)->default('builtin');
            $table->string('file')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('error_messages');
    }
};
