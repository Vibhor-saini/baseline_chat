<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A chat had one pin, kept on the chat. Now a pin is kept on the message, so there can be several. */
return new class extends Migration
{
    public function up(): void
    {
        // Read first: changing the tables can empty these columns (SQLite)
        $pins = DB::table('conversations')->whereNotNull('pinned_message_id')->get(['pinned_message_id', 'pinned_by']);

        Schema::table('messages', function (Blueprint $table) {
            $table->boolean('poll_secret')->default(false);   // only the number of votes shows, never the names
            $table->dateTime('pinned_at')->nullable()->index();
            $table->foreignId('pinned_by')->nullable()->constrained('users')->nullOnDelete();
        });

        foreach ($pins as $chat) {
            DB::table('messages')->where('id', $chat->pinned_message_id)->whereNull('deleted_at')
                ->update(['pinned_at' => now(), 'pinned_by' => $chat->pinned_by]);
        }

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pinned_message_id');
            $table->dropConstrainedForeignId('pinned_by');
        });
    }

    public function down(): void
    {
        $pins = DB::table('messages')->whereNotNull('pinned_at')->orderBy('pinned_at')->orderBy('id')->get(['id', 'conversation_id', 'pinned_by']);

        Schema::table('messages', function (Blueprint $table) {
            $table->dropIndex(['pinned_at']);
            $table->dropConstrainedForeignId('pinned_by');
            $table->dropColumn(['poll_secret', 'pinned_at']);
        });
        Schema::table('conversations', function (Blueprint $table) {
            $table->foreignId('pinned_message_id')->nullable()->constrained('messages')->nullOnDelete();
            $table->foreignId('pinned_by')->nullable()->constrained('users')->nullOnDelete();
        });

        // The newest pin of each chat stays
        foreach ($pins as $message) {
            DB::table('conversations')->where('id', $message->conversation_id)
                ->update(['pinned_message_id' => $message->id, 'pinned_by' => $message->pinned_by]);
        }
    }
};
