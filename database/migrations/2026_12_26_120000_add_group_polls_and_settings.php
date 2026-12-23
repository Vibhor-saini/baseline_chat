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
            $table->boolean('admins_only')->default(false);          // only group admins can send
            $table->string('invite_code', 40)->nullable()->unique(); // null = no invite link
        });

        // A poll is a message of type "poll": its text is the question
        Schema::table('messages', function (Blueprint $table) {
            $table->boolean('poll_multiple')->default(false);        // more than one answer allowed
        });

        Schema::create('poll_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->constrained()->cascadeOnDelete();
            $table->string('text', 100);
        });

        Schema::create('poll_votes', function (Blueprint $table) {
            $table->foreignId('option_id')->constrained('poll_options')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->primary(['option_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('poll_votes');
        Schema::dropIfExists('poll_options');
        // Without its answers a poll is just the question
        DB::table('messages')->where('type', 'poll')->update(['type' => 'text']);

        Schema::table('messages', fn (Blueprint $table) => $table->dropColumn('poll_multiple'));
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropUnique(['invite_code']);
            $table->dropColumn(['admins_only', 'invite_code']);
        });
    }
};
