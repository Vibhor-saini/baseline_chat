<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per group message and person it was sent to: when it reached them
     * and when they read it. A one-to-one chat keeps this on the message itself.
     * Group messages sent before this table have no rows and show one tick.
     */
    public function up(): void
    {
        Schema::create('message_receipts', function (Blueprint $table) {
            $table->foreignId('message_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
            // Read while read receipts were off: the sender isn't told
            $table->boolean('read_hidden')->default(false);

            $table->primary(['message_id', 'user_id']);
            $table->index(['user_id', 'delivered_at']);
            $table->index(['user_id', 'read_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_receipts');
    }
};
