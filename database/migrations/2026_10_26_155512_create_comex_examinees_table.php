<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * People registered for a COMEX date. Personal data (RA 10173). An
     * examinee holds a slot once an official receipt is recorded (`or_no`).
     */
    public function up(): void
    {
        Schema::create('comex_examinees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('schedule_id')->constrained('comex_schedules')->restrictOnDelete();
            $table->string('name');
            $table->date('date_birth');
            $table->string('email');
            $table->string('mobile_no', 32);
            $table->string('agency');
            $table->string('remarks')->nullable();
            $table->string('or_no', 64)->nullable();
            $table->date('or_date')->nullable();
            $table->string('action_officer')->nullable();
            $table->timestamps();

            $table->unique(['name', 'date_birth']);
            $table->index(['schedule_id', 'or_no']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('comex_examinees');
    }
};
