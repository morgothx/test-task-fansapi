<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('refresh_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('profile_id')->constrained()->cascadeOnDelete();
            $table->string('job_uuid')->index();
            $table->unsignedSmallInteger('attempt');
            // Class of the handler the worker actually used (workers do not hot-reload config).
            $table->string('handler');
            // marked_success | applied | confirmed | discarded_older | failed
            $table->string('outcome');
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->integer('rate_limit_limit')->nullable();
            $table->integer('rate_limit_remaining')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refresh_attempts');
    }
};
