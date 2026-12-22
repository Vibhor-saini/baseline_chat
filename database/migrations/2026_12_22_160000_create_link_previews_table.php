<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Title, description and picture of a web page, fetched once per link and
     * shown as a card under every message that starts with that link.
     */
    public function up(): void
    {
        Schema::create('link_previews', function (Blueprint $table) {
            $table->id();
            $table->char('url_hash', 64)->unique();   // sha256 of the url
            $table->text('url');
            $table->string('title', 300)->nullable();
            $table->string('description', 500)->nullable();
            $table->text('image_url')->nullable();
            $table->string('site_name', 120)->nullable();
            $table->boolean('failed')->default(false);  // page could not be read
            $table->timestamp('fetched_at')->nullable();
            $table->timestamps();
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->foreignId('link_preview_id')->nullable()->after('reply_to_id')
                ->constrained('link_previews')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('link_preview_id');
        });
        Schema::dropIfExists('link_previews');
    }
};
