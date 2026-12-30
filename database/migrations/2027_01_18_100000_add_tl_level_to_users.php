<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // TL-1, TL-2 or TL-3. It says nothing for someone who is no team lead.
        Schema::table('users', fn (Blueprint $table) => $table->unsignedTinyInteger('tl_level')->default(1)->after('is_tl'));
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('tl_level'));
    }
};
