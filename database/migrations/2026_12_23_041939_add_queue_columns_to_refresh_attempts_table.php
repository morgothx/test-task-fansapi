<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refresh_attempts', function (Blueprint $table) {
            // The `attempt` column keeps the queue's delivery number; `upstream_attempt` counts real requests.
            $table->string('failure_class', 16)->nullable()->after('failure_reason');
            $table->string('decision', 16)->nullable()->after('failure_class');
            $table->unsignedInteger('delay_ms')->nullable()->after('decision');
            $table->string('held_reason', 32)->nullable()->after('delay_ms');
            $table->string('protection', 3)->nullable()->after('held_reason');
            $table->string('run_id', 26)->nullable()->index()->after('protection');
            $table->unsignedSmallInteger('upstream_attempt')->nullable()->after('run_id');
            $table->timestamp('ready_at', 6)->nullable()->after('upstream_attempt');
            $table->timestamp('started_at', 6)->nullable()->after('ready_at');
            $table->timestamp('finished_at', 6)->nullable()->after('started_at');
            $table->timestamp('next_ready_at', 6)->nullable()->after('finished_at');

            $table->index(['job_uuid', 'attempt']);
        });
    }

    public function down(): void
    {
        Schema::table('refresh_attempts', function (Blueprint $table) {
            $table->dropIndex(['job_uuid', 'attempt']);
            $table->dropColumn([
                'failure_class', 'decision', 'delay_ms', 'held_reason', 'protection', 'run_id',
                'upstream_attempt', 'ready_at', 'started_at', 'finished_at', 'next_ready_at',
            ]);
        });
    }
};
