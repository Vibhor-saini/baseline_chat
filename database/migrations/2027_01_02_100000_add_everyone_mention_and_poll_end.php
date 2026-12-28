<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->boolean('mention_everyone')->default(false);  // a group admin wrote "@everyone"
            $table->dateTime('poll_ends_at')->nullable();         // no votes after this; null = no end
        });
    }

    public function down(): void
    {
        Schema::table('messages', fn (Blueprint $table) => $table->dropColumn(['mention_everyone', 'poll_ends_at']));
    }
};
