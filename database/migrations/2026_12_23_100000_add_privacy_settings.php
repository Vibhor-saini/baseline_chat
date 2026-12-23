<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('show_last_seen')->default(true);
            $table->boolean('show_read_receipts')->default(true);
        });

        // Set when a message is read while either person has read receipts off.
        // It stays set, so turning them on later doesn't reveal old reads.
        Schema::table('messages', function (Blueprint $table) {
            $table->boolean('read_hidden')->default(false)->after('read_at');
        });
    }

    public function down(): void
    {
        Schema::table('messages', fn (Blueprint $table) => $table->dropColumn('read_hidden'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['show_last_seen', 'show_read_receipts']));
    }
};
