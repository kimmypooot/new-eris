<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Computerized examination (COMEX) dates. The legacy `comex_slots` kept a
     * second counter of slots left that every add, move and receipt had to
     * adjust; here only `total_slots` is stored and the rest is counted from
     * the examinees. `published` is the legacy "Publish to COMEXAMS" switch.
     */
    public function up(): void
    {
        Schema::create('comex_schedules', function (Blueprint $table) {
            $table->id();
            $table->date('exam_date')->unique();
            $table->string('exam_type', 16);
            $table->unsignedSmallInteger('total_slots');
            $table->string('remarks')->nullable();
            $table->boolean('published')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('comex_schedules');
    }
};
