<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per examinee CSV imported into a schedule.
     */
    public function up(): void
    {
        Schema::create('enlookup_import_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('schedule_id')->constrained('enlookup_schedules')->cascadeOnDelete();
            $table->string('original_filename');
            $table->unsignedInteger('total_rows');
            $table->unsignedInteger('imported_rows');
            $table->unsignedInteger('skipped_rows');
            $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enlookup_import_logs');
    }
};
