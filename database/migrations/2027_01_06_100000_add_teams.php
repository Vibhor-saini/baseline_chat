<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A team is a group that admins fill, shown in the Teams panel and not among the chats. */
    public function up(): void
    {
        Schema::table('conversations', fn (Blueprint $table) => $table->boolean('is_team')->default(false)->index());
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex(['is_team']);
            $table->dropColumn('is_team');
        });
    }
};
