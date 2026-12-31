<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_addon_policies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->timestamp('sales_close_at')->nullable();
            $table->timestamp('refund_close_at')->nullable();
            $table->unsignedSmallInteger('checkout_minutes')->nullable();
            $table->timestamps();
        });

        Schema::create('event_addons', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->string('code', 80);
            $table->string('name');
            $table->text('description')->nullable();
            $table->unsignedBigInteger('unit_price_baisa');
            $table->string('currency', 3)->default('OMR');
            $table->unsignedInteger('capacity')->nullable();
            $table->boolean('enabled')->default(false);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
            $table->unique(['event_id', 'code']);
            $table->index(['event_id', 'enabled', 'position']);
        });

        Schema::create('event_addon_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_addon_id')->constrained()->cascadeOnDelete();
            $table->foreignId('related_event_addon_id')->constrained('event_addons')->cascadeOnDelete();
            $table->string('type', 20);
            $table->unique(['event_addon_id', 'related_event_addon_id', 'type'], 'event_addon_rules_unique');
            $table->timestamps();
        });

        Schema::create('event_addon_carts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('booking_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('revision')->default(0);
            $table->timestamps();
        });

        Schema::create('event_addon_cart_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_addon_cart_id')->constrained()->cascadeOnDelete();
            $table->foreignId('booking_family_member_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_addon_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['event_addon_cart_id', 'booking_family_member_id', 'event_addon_id'], 'event_addon_cart_lines_unique');
        });

        Schema::create('event_addon_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('booking_id')->constrained()->cascadeOnDelete();
            $table->string('reference', 32)->unique();
            $table->string('idempotency_key', 100);
            $table->char('request_hash', 64);
            $table->string('status', 32)->default('pending_payment');
            $table->unsignedBigInteger('total_baisa');
            $table->string('currency', 3)->default('OMR');
            $table->string('payment_reference', 32)->nullable()->unique();
            $table->text('checkout_url')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->unique(['booking_id', 'idempotency_key'], 'event_addon_order_idempotency');
            $table->index(['status', 'expires_at']);
        });

        Schema::create('event_addon_order_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_addon_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('booking_family_member_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_addon_id')->constrained()->restrictOnDelete();
            $table->string('addon_code_snapshot', 80);
            $table->string('addon_name_snapshot');
            $table->unsignedBigInteger('unit_price_baisa');
            $table->string('currency', 3);
            $table->string('status', 32)->default('reserved');
            // NULL releases this unique claim while preserving the historic line.
            $table->boolean('active_claim')->nullable()->default(true);
            $table->timestamp('released_at')->nullable();
            $table->timestamps();
            $table->unique(['event_addon_order_id', 'booking_family_member_id', 'event_addon_id'], 'event_addon_order_lines_unique');
            $table->unique(['event_addon_id', 'booking_family_member_id', 'active_claim'], 'event_addon_active_claim_unique');
            $table->index(['event_addon_id', 'active_claim']);
        });

        Schema::create('event_addon_refund_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_addon_order_id')->constrained()->cascadeOnDelete();
            $table->string('reference', 32)->unique();
            $table->string('idempotency_key', 100);
            $table->char('request_hash', 64);
            $table->string('status', 32)->default('pending_review');
            $table->text('reason');
            $table->unsignedBigInteger('requested_baisa');
            $table->string('currency', 3);
            $table->string('payment_reference', 32);
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('provider_operation_key', 100)->nullable()->unique();
            $table->timestamps();
            $table->unique(['event_addon_order_id', 'idempotency_key'], 'event_addon_refund_idempotency');
        });

        Schema::create('event_addon_refund_request_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_addon_refund_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_addon_order_line_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('requested_baisa');
            $table->unsignedBigInteger('refunded_baisa')->default(0);
            $table->timestamps();
            $table->unique(['event_addon_refund_request_id', 'event_addon_order_line_id'], 'event_addon_refund_lines_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_addon_refund_request_lines');
        Schema::dropIfExists('event_addon_refund_requests');
        Schema::dropIfExists('event_addon_order_lines');
        Schema::dropIfExists('event_addon_orders');
        Schema::dropIfExists('event_addon_cart_lines');
        Schema::dropIfExists('event_addon_carts');
        Schema::dropIfExists('event_addon_rules');
        Schema::dropIfExists('event_addons');
        Schema::dropIfExists('event_addon_policies');
    }
};
