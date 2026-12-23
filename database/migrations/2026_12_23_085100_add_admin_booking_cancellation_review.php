<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table): void {
            $table->timestamp('admin_cancelled_at')->nullable();
            $table->foreignId('admin_cancelled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('refund_review_required')->default(false)->index();
            $table->timestamp('refund_reviewed_at')->nullable();
            $table->foreignId('refund_reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
        });

        DB::table('permissions')->insertOrIgnore([
            'name' => 'Cancel:Booking',
            'guard_name' => 'web',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('admin_cancelled_by_user_id');
            $table->dropConstrainedForeignId('refund_reviewed_by_user_id');
            $table->dropIndex(['refund_review_required']);
            $table->dropColumn(['admin_cancelled_at', 'refund_review_required', 'refund_reviewed_at']);
        });
        // Preserve permission assignments made by administrators.
    }
};
