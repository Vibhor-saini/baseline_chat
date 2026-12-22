<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A chat the user moved out of the main list into "Archived". */
    public function up(): void
    {
        Schema::table('conversation_user', function (Blueprint $table) {
            $table->boolean('is_archived')->default(false)->after('draft');
        });
    }

    public function down(): void
    {
        Schema::table('conversation_user', function (Blueprint $table) {
            $table->dropColumn('is_archived');
        });
    }
};
