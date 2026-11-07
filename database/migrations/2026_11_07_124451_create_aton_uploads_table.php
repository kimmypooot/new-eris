<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ATON uploads: a multi-page certificate PDF waiting to be, being, or
     * already split into one PDF per examinee. The original stays on the
     * private disk so it can be split again.
     */
    public function up(): void
    {
        Schema::create('aton_uploads', function (Blueprint $table) {
            $table->id();
            $table->string('original_name');
            $table->string('path');
            $table->unsignedBigInteger('size');
            $table->string('status', 16)->default('queued')->index();
            $table->unsignedInteger('total_pages')->default(0);
            $table->unsignedInteger('pages_done')->default(0);
            $table->unsignedInteger('written')->default(0);
            $table->unsignedInteger('flagged')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->text('error_message')->nullable();
            $table->json('carry_over')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('aton_uploads');
    }
};
