<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refresh_attempts', function (Blueprint $table) {
            // PostgreSQL does not index a foreign key by itself; every "attempts of this profile" read needs it.
            $table->index('profile_id');
        });
    }

    public function down(): void
    {
        Schema::table('refresh_attempts', function (Blueprint $table) {
            $table->dropIndex(['profile_id']);
        });
    }
};
