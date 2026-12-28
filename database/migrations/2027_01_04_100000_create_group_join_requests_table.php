<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            // People who open the invite link wait until a group admin says yes
            $table->boolean('join_approval')->default(true);
        });

        // Only the waiting ones: a row goes away when it is approved, declined or taken back
        Schema::create('group_join_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->unique(['conversation_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('group_join_requests');
        Schema::table('conversations', fn (Blueprint $table) => $table->dropColumn('join_approval'));
    }
};
