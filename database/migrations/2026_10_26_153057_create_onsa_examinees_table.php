<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Online Notice of School Assignment examinees. The legacy app kept one
     * table per examination (db_onsa_prof, _subprof, _foe, _poe, _bclte);
     * here they are one table with an `exam` column. Personal data (RA 10173).
     */
    public function up(): void
    {
        Schema::create('onsa_examinees', function (Blueprint $table) {
            $table->id();
            $table->string('exam', 16);
            $table->string('examinee_no', 32);
            $table->string('lname');
            $table->string('fname');
            $table->string('ext_name', 32)->nullable();
            $table->string('mname')->nullable();
            $table->string('minitial', 8)->nullable();
            $table->string('school')->nullable();
            $table->string('room_no', 16)->nullable();
            $table->string('birth_date', 32)->nullable();
            $table->string('birth_place')->nullable();
            $table->string('pwd_status', 32)->nullable();
            $table->timestamps();

            $table->unique(['exam', 'examinee_no']);
            $table->index('lname');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('onsa_examinees');
    }
};
