<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI assistance.
 *
 * - media: FreeSWITCH's media statistics for a leg (codec, media addresses,
 *   RTP packets in and out, MOS, jitter, both SDPs). The customer's leg on the
 *   call record, the carrier's leg on each attempt (staged with the leg's
 *   timings until the call record exists). Kept for every call from now on;
 *   the AI diagnosis reads them ("no audio" is usually visible here).
 * - ai_diagnoses: Call records → a call → Diagnose with AI. One conversation
 *   with ChatGPT or Claude about one call: the admin's notes, the AI's
 *   reports, and follow-up questions.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['cdrs', 'cdr_attempts', 'cdr_leg_timings'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->jsonb('media')->nullable());
        }

        Schema::create('ai_diagnoses', function (Blueprint $table) {
            $table->id();
            // cdrs is partitioned by month (id + started_at), so no foreign key.
            $table->unsignedBigInteger('cdr_id')->index();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider', 16);         // openai | anthropic
            $table->string('model', 64);
            $table->string('status', 16);           // thinking | done | failed
            $table->jsonb('messages');              // [{role: user|assistant, content, at}]
            $table->text('error')->nullable();
            $table->jsonb('usage')->nullable();     // tokens used, added up
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_diagnoses');
        foreach (['cdrs', 'cdr_attempts', 'cdr_leg_timings'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('media'));
        }
    }
};
