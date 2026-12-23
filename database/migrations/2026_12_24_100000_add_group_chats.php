<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A group is a conversation with is_group = true: it has a name, an optional
     * photo and its people in group_members, and no user_one / user_two.
     */
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->unsignedBigInteger('user_one_id')->nullable()->change();
            $table->unsignedBigInteger('user_two_id')->nullable()->change();
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->boolean('is_group')->default(false);
            $table->string('name', 60)->nullable();
            $table->string('photo')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('group_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 10)->default('member');   // 'admin' or 'member'
            // Everything up to this message is read. Kept per person, because
            // messages.read_at can only say it for one reader.
            $table->unsignedBigInteger('last_read_message_id')->default(0);
            $table->timestamps();

            $table->unique(['conversation_id', 'user_id']);
        });
    }

    /** Groups cannot exist without these columns, so undoing this deletes them. */
    public function down(): void
    {
        Schema::dropIfExists('group_members');
        DB::table('conversations')->where('is_group', true)->delete();

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn(['is_group', 'name', 'photo']);
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->unsignedBigInteger('user_one_id')->nullable(false)->change();
            $table->unsignedBigInteger('user_two_id')->nullable(false)->change();
        });
    }
};
