<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Requests for the right to edit a task someone else holds. The owner
     * grants or denies; `notified` and `transfer_notified` say whether the
     * requester and the previous editor have been told.
     */
    public function up(): void
    {
        Schema::create('osus_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('osus_task_id')->constrained('osus_tasks')->cascadeOnDelete();
            $table->foreignId('requester_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('target_owner_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('previous_editor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason');
            $table->string('status', 16)->default('pending')->index();
            $table->boolean('notified')->default(false);
            $table->boolean('transfer_notified')->default(false);
            $table->foreignId('decided_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('denial_reason')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('osus_requests');
    }
};
