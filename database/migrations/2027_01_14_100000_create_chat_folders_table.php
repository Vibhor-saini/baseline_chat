<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Everyone's own folders for their chats, such as "Clients"
        Schema::create('chat_folders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 30);
            $table->timestamps();
        });

        // Deleting a folder only takes its chats out of it
        Schema::table('conversation_user', function (Blueprint $table) {
            $table->foreignId('folder_id')->nullable()->constrained('chat_folders')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('conversation_user', fn (Blueprint $table) => $table->dropConstrainedForeignId('folder_id'));
        Schema::dropIfExists('chat_folders');
    }
};
