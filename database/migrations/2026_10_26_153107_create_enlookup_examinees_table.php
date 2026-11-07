<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The people on a schedule. Personal data (RA 10173): staff-only here.
     * Deleting a schedule deletes its examinees, as in the legacy app.
     */
    public function up(): void
    {
        Schema::create('enlookup_examinees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('schedule_id')->constrained('enlookup_schedules')->cascadeOnDelete();
            $table->string('examinee_no', 32);
            $table->string('lname');
            $table->string('fname');
            $table->string('mname')->nullable();
            $table->date('date_birth');
            $table->timestamps();

            $table->unique(['schedule_id', 'examinee_no']);
            $table->index('lname');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enlookup_examinees');
    }
};
