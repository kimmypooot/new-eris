<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * OSUS tasks: one piece of work in one of the OSUS tools, held by one
     * editor at a time. The tool's own state lives in `payload`.
     */
    public function up(): void
    {
        Schema::create('osus_tasks', function (Blueprint $table) {
            $table->id();
            $table->string('task_key', 64)->unique();
            $table->string('module', 64)->index();
            $table->string('label');
            $table->string('stage', 32)->default('ready')->index();
            $table->foreignId('editor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('permission_owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('uploader_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('active')->default(false);
            $table->unsignedInteger('row_count')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('osus_tasks');
    }
};
