<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Correction of Personal Information (COPI): the Commission's resolutions
     * correcting an examinee's record, with the resolution file.
     */
    public function up(): void
    {
        Schema::create('copi_records', function (Blueprint $table) {
            $table->id();
            $table->string('name')->index();
            $table->json('subjects');
            $table->string('docket_no');
            $table->string('reso_no');
            $table->date('date_reso');
            $table->string('decision');
            $table->string('error');
            $table->string('correction');
            $table->string('remarks')->nullable();
            $table->string('file_path')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('copi_records');
    }
};
