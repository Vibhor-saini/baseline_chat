<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Bold, colours, lists and so on, kept next to the plain text (see App\Services\RichText). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', fn (Blueprint $table) => $table->mediumText('body_format')->nullable()->after('body'));
        Schema::table('conversation_user', fn (Blueprint $table) => $table->mediumText('draft_format')->nullable()->after('draft'));
    }

    public function down(): void
    {
        Schema::table('messages', fn (Blueprint $table) => $table->dropColumn('body_format'));
        Schema::table('conversation_user', fn (Blueprint $table) => $table->dropColumn('draft_format'));
    }
};
