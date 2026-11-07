<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One uploaded school list (a PDF, an image or an Excel template). `path`
     * is relative to the `hge` disk. A second list for the same school and
     * school year takes the next `upload_number`.
     */
    public function up(): void
    {
        Schema::create('hge_uploads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained('hge_schools');
            $table->string('school_year', 9);
            $table->string('original_filename');
            $table->string('stored_filename');
            $table->string('path', 500);
            $table->unsignedBigInteger('file_size');
            $table->char('file_hash', 64)->index();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('upload_number')->default(1);
            $table->string('extraction_status', 16)->default('pending');
            $table->unsignedInteger('records_extracted')->default(0);
            $table->unsignedInteger('total_pages')->nullable();
            $table->unsignedInteger('extracted_through_page')->default(0);
            $table->timestamps();

            $table->unique(['school_id', 'school_year', 'upload_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hge_uploads');
    }
};
