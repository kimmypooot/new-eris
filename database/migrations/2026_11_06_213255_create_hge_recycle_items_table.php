<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Anything else removed (an upload, a school, an OCR keyword) as a JSON
     * snapshot that can be put back. `bin_file` is the removed file's name in
     * the `recycle_bin` folder of the `hge` disk.
     */
    public function up(): void
    {
        Schema::create('hge_recycle_items', function (Blueprint $table) {
            $table->id();
            $table->string('item_type', 16)->index();
            $table->unsignedBigInteger('original_id');
            $table->string('label');
            $table->string('details', 500)->default('');
            $table->longText('payload');
            $table->string('bin_file')->nullable();
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('deleted_at')->useCurrent()->index();
            $table->string('deleted_reason', 500)->default('');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hge_recycle_items');
    }
};
