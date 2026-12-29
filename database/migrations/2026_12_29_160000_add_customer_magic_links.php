<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->boolean('passwordless_only')->default(false);
            $table->timestamp('passwordless_consented_at')->nullable();
            $table->string('passwordless_consent_version', 48)->nullable();
        });

        Schema::create('customer_magic_links', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->nullable()->constrained()->cascadeOnDelete();
            $table->uuid('reference')->unique();
            $table->string('token_hash', 64)->unique();
            $table->text('phone_number');
            $table->text('requested_name')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('customers')->where('passwordless_only', true)->exists()) {
            throw new RuntimeException('Cannot roll back passwordless authentication while passwordless accounts exist.');
        }

        Schema::dropIfExists('customer_magic_links');
        Schema::table('customers', function (Blueprint $table): void {
            $table->dropColumn(['passwordless_only', 'passwordless_consented_at', 'passwordless_consent_version']);
        });
    }
};
