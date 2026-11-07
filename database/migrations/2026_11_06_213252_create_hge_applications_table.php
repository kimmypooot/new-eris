<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Records that a graduate's Latin Honor was filed (and later approved) as
     * an HGE application. One per graduate.
     */
    public function up(): void
    {
        Schema::create('hge_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('graduate_id')->unique()->constrained('hge_graduates');
            $table->foreignId('applied_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('application_date');
            $table->date('approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hge_applications');
    }
};
