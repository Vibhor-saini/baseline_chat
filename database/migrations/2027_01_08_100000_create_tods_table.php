<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The tasks of one person for one day in a team
        Schema::create('tods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->json('projects');   // see App\Models\Tod
            $table->timestamps();
            $table->unique(['conversation_id', 'day', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tods');
    }
};
