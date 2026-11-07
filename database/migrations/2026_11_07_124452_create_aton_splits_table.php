<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ATON splits: one examinee's certificate, a single-page PDF named
     * CSEPPT_NAME_EXAMNO. A page whose text could not be read, or whose name
     * collided with another split, is flagged for review instead of dropped.
     */
    public function up(): void
    {
        Schema::create('aton_splits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('aton_upload_id')->nullable()->constrained('aton_uploads')->cascadeOnDelete();
            $table->unsignedInteger('page')->nullable();
            $table->string('cseppt', 32)->index();
            $table->string('name')->index();
            $table->string('exam_no', 32)->index();
            $table->string('filename')->unique();
            $table->string('path');
            $table->string('signatory_name')->nullable();
            $table->string('signatory_title')->nullable();
            $table->timestamp('printed_at')->nullable();
            $table->boolean('needs_review')->default(false)->index();
            $table->string('review_reason', 32)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('aton_splits');
    }
};
