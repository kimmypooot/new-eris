<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * HGE (Honor Graduate Eligibility): the schools and campuses that submit
     * Latin Honor graduate lists. A school and campus pair is unique.
     */
    public function up(): void
    {
        Schema::create('hge_schools', function (Blueprint $table) {
            $table->id();
            $table->string('school_name');
            $table->string('address', 500)->default('');
            $table->string('campus')->default('');
            $table->string('status', 16)->default('active');
            $table->timestamps();

            $table->unique(['school_name', 'campus']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hge_schools');
    }
};
