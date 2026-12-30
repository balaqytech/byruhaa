<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->boolean('requires_contract')->nullable();
        });
        Schema::table('bookings', function (Blueprint $table): void {
            $table->boolean('contract_required')->nullable();
            $table->longText('contract_terms_snapshot')->nullable();
        });

        DB::table('events')->select(['id', 'contract_terms_html'])->whereNotNull('contract_terms_html')->chunkById(100, function ($events): void {
            foreach ($events as $event) {
                if (preg_match('/[^\s\p{Z}]/u', html_entity_decode(strip_tags((string) $event->contract_terms_html))) === 1) {
                    DB::table('events')->where('id', $event->id)->update(['requires_contract' => true]);
                }
            }
        });

        // Retain interest registration without advertising an unresolved booking as open.
        DB::table('events')->whereNull('requires_contract')->where('enrollment_status', 'booking_open')
            ->update(['enrollment_status' => 'interest_open']);

        // Existing generated contracts prove that a contract was required. Preserve their rendered text.
        DB::table('bookings')->whereIn('id', DB::table('booking_family_members')
            ->join('event_contracts', 'event_contracts.booking_family_member_id', '=', 'booking_family_members.id')
            ->select('booking_family_members.booking_id'))
            ->update(['contract_required' => true]);
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table): void {
            $table->dropColumn(['contract_required', 'contract_terms_snapshot']);
        });
        Schema::table('events', function (Blueprint $table): void {
            $table->dropColumn('requires_contract');
        });
    }
};
