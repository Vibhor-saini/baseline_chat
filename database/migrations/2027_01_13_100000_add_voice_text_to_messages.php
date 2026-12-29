<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What is said in a voice message, once somebody asked the AI to write it down. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', fn (Blueprint $table) => $table->text('voice_text')->nullable()->after('duration'));
    }

    public function down(): void
    {
        Schema::table('messages', fn (Blueprint $table) => $table->dropColumn('voice_text'));
    }
};
