<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            // Failure bookkeeping lives apart from last_success_at: one never overwrites the other.
            $table->timestamp('last_failure_at')->nullable()->after('last_success_at');
            // Fixed reason code (never response content).
            $table->string('last_failure_reason', 64)->nullable()->after('last_failure_at');
            // Whitelisted, size-capped public fields (name, about, counts).
            $table->json('details')->nullable()->after('revision');
            // The due-profile query filters on it.
            $table->index('last_attempt_at');
        });
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropIndex(['last_attempt_at']);
            $table->dropColumn(['last_failure_at', 'last_failure_reason', 'details']);
        });
    }
};
