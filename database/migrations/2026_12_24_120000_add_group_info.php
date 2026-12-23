<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->string('description', 500)->nullable();
            // Goes up when someone leaves a group, which moves the group to a new
            // live channel: a page they still have open stops getting messages.
            $table->unsignedInteger('channel_key')->default(0);
        });
    }

    public function down(): void
    {
        // Lines like "Asha added Ravi" would show up as ordinary messages
        DB::table('messages')->where('type', 'system')->delete();

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn(['description', 'channel_key']);
        });
    }
};
