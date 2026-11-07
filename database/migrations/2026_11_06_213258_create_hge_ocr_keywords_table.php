<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Course abbreviations added by an administrator for the text and OCR
     * readers, always uppercase.
     */
    public function up(): void
    {
        Schema::create('hge_ocr_keywords', function (Blueprint $table) {
            $table->id();
            $table->string('keyword', 50)->unique();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hge_ocr_keywords');
    }
};
