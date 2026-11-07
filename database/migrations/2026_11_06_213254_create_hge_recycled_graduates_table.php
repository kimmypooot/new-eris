<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Graduate records removed from the database, kept so they can be restored
     * under their original id. No foreign keys: the upload or school may be
     * gone by the time one is restored.
     */
    public function up(): void
    {
        Schema::create('hge_recycled_graduates', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('original_id')->index();
            $table->unsignedBigInteger('upload_id');
            $table->unsignedBigInteger('school_id');
            $table->string('graduate_name');
            $table->string('course')->default('');
            $table->string('latin_honor', 20);
            $table->date('graduation_date')->nullable();
            $table->unsignedSmallInteger('graduation_year');
            $table->string('source', 8)->nullable();
            $table->timestamp('original_created_at')->nullable();
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('deleted_at')->useCurrent()->index();
            $table->string('deleted_reason', 500)->default('');
            $table->string('deleted_via', 20)->default('manual');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hge_recycled_graduates');
    }
};
