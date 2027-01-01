<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_mcp_operation_receipts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('staff_id')->constrained('users')->cascadeOnDelete();
            $table->string('request_key_hash', 64);
            $table->string('request_hash', 64);
            $table->string('tool', 100);
            $table->json('result');
            $table->timestamp('created_at');
            $table->unique(['staff_id', 'request_key_hash'], 'staff_mcp_receipts_staff_key_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_mcp_operation_receipts');
    }
};
