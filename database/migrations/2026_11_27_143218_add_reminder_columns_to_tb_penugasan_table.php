<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tb_penugasan', function (Blueprint $table) {
            $table->timestamp('reminded_h1_day_at')->nullable()->after('waktu_penugasan');
            $table->timestamp('reminded_h1_hour_at')->nullable()->after('reminded_h1_day_at');
        });
    }

    public function down(): void
    {
        Schema::table('tb_penugasan', function (Blueprint $table) {
            $table->dropColumn(['reminded_h1_day_at', 'reminded_h1_hour_at']);
        });
    }
};