<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public_ratings', function (Blueprint $table) {
            $table->id();
            $table->string('anonymous_id', 100)->unique();
            $table->unsignedTinyInteger('rating'); // 1 - 5
            $table->text('saran')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('public_ratings');
    }
};