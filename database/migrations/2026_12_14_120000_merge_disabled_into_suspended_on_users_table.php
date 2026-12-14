<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Disabled" (is_active) and "Suspended" (account_status) did the same job.
 * account_status is now the only switch. Accounts that were disabled become
 * suspended, so nobody gets access back by accident; an admin can reactivate them.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->where('is_active', false)->update(['account_status' => 'suspended']);

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_active');
        });
    }

    public function down(): void
    {
        // Suspended accounts stay blocked through account_status, so every
        // account can safely get the default here.
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_active')->default(true)->after('is_admin');
        });
    }
};
