<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Told to the owner of a task when an administrator takes it over.
     */
    public function up(): void
    {
        Schema::create('osus_takeover_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('osus_task_id')->constrained('osus_tasks')->cascadeOnDelete();
            $table->foreignId('target_owner_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('taken_by_id')->constrained('users')->cascadeOnDelete();
            $table->boolean('notified')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('osus_takeover_notifications');
    }
};
