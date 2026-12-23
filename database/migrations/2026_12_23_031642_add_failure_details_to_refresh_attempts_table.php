<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refresh_attempts', function (Blueprint $table) {
            $table->string('failure_reason', 64)->nullable()->after('outcome');
            $table->unsignedBigInteger('incoming_revision')->nullable()->after('failure_reason');
            $table->unsignedBigInteger('stored_revision')->nullable()->after('incoming_revision');
        });
    }

    public function down(): void
    {
        Schema::table('refresh_attempts', function (Blueprint $table) {
            $table->dropColumn(['failure_reason', 'incoming_revision', 'stored_revision']);
        });
    }
};
