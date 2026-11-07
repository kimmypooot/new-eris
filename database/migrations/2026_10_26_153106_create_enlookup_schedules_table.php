<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Examination schedules whose examinee lists the public ENLOOKUP page
     * searches. `created_at` is the legacy "date uploaded".
     */
    public function up(): void
    {
        Schema::create('enlookup_schedules', function (Blueprint $table) {
            $table->id();
            $table->string('exam_title');
            $table->date('exam_date')->index();
            $table->string('status', 16)->default('active')->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enlookup_schedules');
    }
};
