<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('two_factor_secret')->nullable();             // encrypted; null = off
            $table->text('two_factor_recovery')->nullable();           // hashes of the unused recovery codes
            $table->unsignedBigInteger('two_factor_step')->nullable(); // last code used, so it can't be used again
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['two_factor_secret', 'two_factor_recovery', 'two_factor_step']));
    }
};
