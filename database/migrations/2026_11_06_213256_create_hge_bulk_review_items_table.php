<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An applicant from a bulk filing file that could not be matched with
     * confidence, waiting for a person to file, approve or dismiss it.
     */
    public function up(): void
    {
        Schema::create('hge_bulk_review_items', function (Blueprint $table) {
            $table->id();
            $table->char('person_key', 40)->unique();
            $table->string('last_name', 120);
            $table->string('first_name', 120);
            $table->char('mi', 1)->default('');
            $table->string('middle_name', 120)->default('');
            $table->string('ext_name', 20)->default('');
            $table->date('application_date');
            $table->string('reason', 16);
            $table->text('candidate_ids');
            $table->string('source_filename', 100)->default('');
            $table->unsignedInteger('file_row')->default(0);
            $table->string('status', 16)->default('pending');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->unsignedBigInteger('resolved_graduate_id')->nullable();
            $table->timestamps();

            $table->index(['status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hge_bulk_review_items');
    }
};
