<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Until when the status text is shown; null = until the person removes it
        Schema::table('users', fn (Blueprint $table) => $table->timestamp('status_quote_until')->nullable()->after('status_quote'));
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('status_quote_until'));
    }
};
