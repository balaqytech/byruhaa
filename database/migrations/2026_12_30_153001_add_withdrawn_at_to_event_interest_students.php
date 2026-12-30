<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_interest_students', function (Blueprint $table): void {
            $table->timestamp('withdrawn_at')->nullable();
        });

        DB::table('event_interest_students')
            ->whereIn('event_interest_id', DB::table('event_interests')->where('status', 'withdrawn')->select('id'))
            ->update(['withdrawn_at' => now()]);
    }

    public function down(): void
    {
        if (DB::table('event_interest_students')->whereNotNull('withdrawn_at')->exists()) {
            throw new RuntimeException('Cannot roll back while withdrawn student records exist.');
        }

        Schema::table('event_interest_students', function (Blueprint $table): void {
            $table->dropColumn('withdrawn_at');
        });
    }
};
