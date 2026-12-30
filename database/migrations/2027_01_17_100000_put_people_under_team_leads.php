<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The team lead a person works under in this team. Empty: they add their own TOD.
        Schema::table('group_members', fn (Blueprint $table) => $table->foreignId('tl_id')->nullable()->constrained('users')->nullOnDelete());

        // A team can have several team leads, each with their own "Please note"
        Schema::table('tod_notes', function (Blueprint $table) {
            $table->foreignId('lead_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->unique(['conversation_id', 'day', 'lead_id']);
        });
        Schema::table('tod_notes', fn (Blueprint $table) => $table->dropUnique(['conversation_id', 'day']));
    }

    public function down(): void
    {
        Schema::table('tod_notes', fn (Blueprint $table) => $table->unique(['conversation_id', 'day']));
        Schema::table('tod_notes', function (Blueprint $table) {
            $table->dropUnique(['conversation_id', 'day', 'lead_id']);
            $table->dropConstrainedForeignId('lead_id');
        });
        Schema::table('group_members', fn (Blueprint $table) => $table->dropConstrainedForeignId('tl_id'));
    }
};
