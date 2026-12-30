<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A team lead (TL) writes the TOD of everyone in their teams
        Schema::table('users', fn (Blueprint $table) => $table->boolean('is_tl')->default(false)->after('is_admin'));
        // Who wrote it. Empty for the ones from before: everyone wrote their own.
        Schema::table('tods', fn (Blueprint $table) => $table->foreignId('filled_by')->nullable()->constrained('users')->nullOnDelete());
        // The "Please note" under the TOD of a team
        Schema::create('tod_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->text('note');
            $table->timestamps();
            $table->unique(['conversation_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tod_notes');
        Schema::table('tods', fn (Blueprint $table) => $table->dropConstrainedForeignId('filled_by'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('is_tl'));
    }
};
