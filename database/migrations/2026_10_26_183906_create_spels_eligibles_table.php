<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * People granted a special eligibility. The legacy app kept one table per
     * eligibility (db_hge, db_boe, db_cat1 ...); here they are one table with
     * an `eligibility` column. Personal data (RA 10173).
     */
    public function up(): void
    {
        Schema::create('spels_eligibles', function (Blueprint $table) {
            $table->id();
            $table->string('eligibility', 16);
            $table->string('certno', 64);
            $table->date('issue_date')->nullable();
            $table->date('eff_date')->nullable();
            $table->string('lname');
            $table->string('fname');
            $table->string('mname')->nullable();
            $table->string('extname', 32)->nullable();
            $table->date('birth_date')->nullable();
            $table->string('birth_place')->nullable();
            $table->timestamps();

            $table->unique(['eligibility', 'certno']);
            $table->index(['eligibility', 'lname']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('spels_eligibles');
    }
};
