<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Carrier rules: change the number sent to one carrier. A rule matches a
 * dialled number that starts with cut_digits and whose length is within
 * min_length..max_length; the number sent is add_digits followed by the rest
 * of the number. softswitch_route() applies them (database/sql/).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('carrier_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trunk_id')->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(true);
            $table->string('name', 100);
            $table->string('cut_digits', 32)->default('');
            $table->string('add_digits', 32)->default('');
            $table->unsignedSmallInteger('min_length')->nullable();
            $table->unsignedSmallInteger('max_length')->nullable();
            $table->timestamps();
            $table->index(['trunk_id', 'enabled']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('carrier_rules');
    }
};
