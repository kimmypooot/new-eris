<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A duplicate an administrator confirmed and removed, kept against the
     * original record it duplicated. No foreign keys, so removing or moving
     * the original is never blocked.
     */
    public function up(): void
    {
        Schema::create('hge_duplicate_findings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('original_graduate_id')->index();
            $table->unsignedBigInteger('upload_id')->nullable();
            $table->string('duplicate_name')->default('');
            $table->string('school')->default('');
            $table->string('course')->default('');
            $table->string('latin_honor', 30)->default('');
            $table->unsignedSmallInteger('graduation_year')->nullable();
            $table->date('graduation_date')->nullable();
            $table->string('source_filename')->default('');
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('found_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hge_duplicate_findings');
    }
};
