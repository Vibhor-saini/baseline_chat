<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('message_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('reporter_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('sender_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 20);
            $table->string('note', 500)->nullable();

            // The message as it was when reported: the sender may change or delete it
            $table->string('sender_name');
            $table->string('message_type', 20);
            $table->text('message_text')->nullable();
            $table->timestamp('sent_at')->nullable();

            // The admin's decision
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('message_deleted')->default(false);
            $table->boolean('sender_suspended')->default(false);
            $table->timestamps();

            $table->unique(['message_id', 'reporter_id']);
            $table->index('closed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_reports');
    }
};
