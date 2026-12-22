<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A message the user started typing in a chat and has not sent yet. */
    public function up(): void
    {
        Schema::table('conversation_user', function (Blueprint $table) {
            $table->text('draft')->nullable()->after('muted_until');
        });
    }

    public function down(): void
    {
        Schema::table('conversation_user', function (Blueprint $table) {
            $table->dropColumn('draft');
        });
    }
};
