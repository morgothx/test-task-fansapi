<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            // When the scheduler last queued this profile. The due scan skips a profile marked less than one
            // unique-job lifetime ago, so work that is already pending is not scheduled again every minute.
            $table->timestamp('refresh_queued_at')->nullable()->after('last_attempt_at');
        });
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn('refresh_queued_at');
        });
    }
};
