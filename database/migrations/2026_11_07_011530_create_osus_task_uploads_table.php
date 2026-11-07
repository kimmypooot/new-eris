<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Spreadsheets handed to an OSUS tool. The legacy app kept them base64
     * encoded in the table; here the file is on the private disk.
     */
    public function up(): void
    {
        Schema::create('osus_task_uploads', function (Blueprint $table) {
            $table->id();
            $table->string('upload_key', 64)->unique();
            $table->string('module', 64)->index();
            $table->string('filename');
            $table->string('path');
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('osus_task_uploads');
    }
};
