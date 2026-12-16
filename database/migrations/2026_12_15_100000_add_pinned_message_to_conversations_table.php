<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One pinned message per chat, shown to both people at the top of the chat. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->foreignId('pinned_message_id')->nullable()->constrained('messages')->nullOnDelete();
            $table->foreignId('pinned_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pinned_message_id');
            $table->dropConstrainedForeignId('pinned_by');
        });
    }
};
