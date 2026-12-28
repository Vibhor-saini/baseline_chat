<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('thread_replies', function (Blueprint $table) {
            $table->string('type', 10)->default('text');   // text, image or file
            $table->string('file_path')->nullable();
            $table->string('file_name')->nullable();
            $table->timestamp('edited_at')->nullable();
        });

        Schema::table('tasks', function (Blueprint $table) {
            // On the group's own list: every member can change it and tick it off
            $table->boolean('for_group')->default(false);
            // Null = anyone in the group can do it
            $table->unsignedBigInteger('assigned_to')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('tasks')->whereNull('assigned_to')->delete();
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn('for_group');
            $table->unsignedBigInteger('assigned_to')->nullable(false)->change();
        });

        Schema::table('thread_replies', fn (Blueprint $table) => $table->dropColumn(['type', 'file_path', 'file_name', 'edited_at']));
    }
};
