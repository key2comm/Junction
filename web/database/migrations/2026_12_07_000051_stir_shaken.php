<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * STIR/SHAKEN (Settings → STIR/SHAKEN), off until an admin turns it on.
 *
 * accounts.stir_attest: sign this customer's calls to vendors with our
 *   certificate at attestation A, B or C (null: don't sign). Calls that
 *   already carry an Identity header are passed on unchanged instead.
 * accounts.stir_verify: check the Identity header on calls from this customer:
 *   off, record (the result goes in the CDR) or reject (a bad signature is refused with 438).
 * cdrs.stir_attest / stir_verstat: what the call was signed with ("A", "B",
 *   "C" or "passthrough") and the verification result.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->string('stir_attest', 1)->nullable();
            $table->string('stir_verify', 8)->default('off');
        });
        Schema::table('cdrs', function (Blueprint $table) {
            $table->string('stir_attest', 12)->nullable();
            $table->string('stir_verstat', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('cdrs', fn (Blueprint $table) => $table->dropColumn(['stir_attest', 'stir_verstat']));
        Schema::table('accounts', fn (Blueprint $table) => $table->dropColumn(['stir_attest', 'stir_verify']));
    }
};
