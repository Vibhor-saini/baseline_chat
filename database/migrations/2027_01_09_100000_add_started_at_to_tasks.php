<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Set while somebody works on it: the "Doing" column of the task board
        Schema::table('tasks', fn (Blueprint $table) => $table->timestamp('started_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('tasks', fn (Blueprint $table) => $table->dropColumn('started_at'));
    }
};
