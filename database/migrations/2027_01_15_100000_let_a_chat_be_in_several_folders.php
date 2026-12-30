<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_folder_items', function (Blueprint $table) {
            $table->foreignId('folder_id')->constrained('chat_folders')->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->primary(['folder_id', 'conversation_id']);
        });

        DB::table('chat_folder_items')->insertUsing(['folder_id', 'conversation_id'],
            DB::table('conversation_user')->whereNotNull('folder_id')->select('folder_id', 'conversation_id'));

        Schema::table('conversation_user', fn (Blueprint $table) => $table->dropConstrainedForeignId('folder_id'));
    }

    public function down(): void
    {
        Schema::table('conversation_user', fn (Blueprint $table) => $table->foreignId('folder_id')->nullable()->constrained('chat_folders')->nullOnDelete());

        // One folder for each chat again: the last one it was put in
        foreach (DB::table('chat_folder_items')->join('chat_folders', 'chat_folders.id', '=', 'folder_id')->orderBy('folder_id')->get(['folder_id', 'conversation_id', 'user_id']) as $item) {
            DB::table('conversation_user')->where('conversation_id', $item->conversation_id)->where('user_id', $item->user_id)->update(['folder_id' => $item->folder_id]);
        }
        Schema::dropIfExists('chat_folder_items');
    }
};
