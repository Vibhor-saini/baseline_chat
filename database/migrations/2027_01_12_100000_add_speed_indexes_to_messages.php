<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Unread counts, ticks and the Files and Photos tabs look these up on every click. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->index(['conversation_id', 'read_at']);
            $table->index(['conversation_id', 'delivered_at']);
            $table->index(['conversation_id', 'type']);
            $table->index('created_at');   // the dashboard's count for today
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            // MySQL needs one index on the foreign key; it may have dropped its own
            if (! Schema::hasIndex('messages', 'messages_conversation_id_foreign')) {
                $table->index('conversation_id', 'messages_conversation_id_foreign');
            }
            $table->dropIndex(['conversation_id', 'read_at']);
            $table->dropIndex(['conversation_id', 'delivered_at']);
            $table->dropIndex(['conversation_id', 'type']);
            $table->dropIndex(['created_at']);
        });
    }
};
