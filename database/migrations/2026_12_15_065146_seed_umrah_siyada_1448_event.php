<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const SLUG = 'umrah-siyada-1448';

    public function up(): void
    {
        DB::transaction(function (): void {
            if (DB::table('events')->where('slug', self::SLUG)->exists()) {
                return;
            }

            $timestamps = ['created_at' => now(), 'updated_at' => now()];
            $eventId = DB::table('events')->insertGetId([
                'slug' => self::SLUG,
                'name' => 'عمرة السيادة ١٤٤٨',
                'type' => 'trip',
                'status' => 'published',
                'enrollment_status' => 'booking_open',
                'landing_page_key' => self::SLUG,
                'excerpt' => 'رحلة إلى البيت العتيق بصحبة أبي بلج، لفتيان الصفوف من السابع إلى التاسع.',
                'description_html' => '<p>تبدأ الرحلة في بيرحاء بإبراء يوم ٤ يناير ٢٠٢٧، ثم تنطلق إلى مكة في ٦ يناير. البرنامج يشمل خمس ليالٍ في مكة وزيارة المدينة المنورة.</p>',
                'participant_extra_fields' => '[]',
                'location' => 'بيرحاء بإبراء، مكة المكرمة والمدينة المنورة',
                'starts_at' => '2027-01-03 20:00:00',
                'ends_at' => '2027-01-12 19:59:59',
                'seat_capacity' => 40,
                'price_baisa' => 299000,
                'currency' => 'OMR',
                ...$timestamps,
            ]);

            $discount = ['event_id' => $eventId, 'currency' => 'OMR', 'is_active' => true, ...$timestamps];
            DB::table('discounts')->insert([
                [...$discount, 'name' => 'التسجيل المبكر', 'amount_baisa' => 50000, 'minimum_family_members' => null, 'ends_at' => '2026-12-26 19:59:59'],
                [...$discount, 'name' => 'سعر المجموعات', 'amount_baisa' => 70000, 'minimum_family_members' => 3, 'ends_at' => null],
            ]);
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            $eventId = DB::table('events')->where('slug', self::SLUG)->where('landing_page_key', self::SLUG)->value('id');

            if ($eventId === null || DB::table('bookings')->where('event_id', $eventId)->exists()) {
                return;
            }

            DB::table('discounts')->where('event_id', $eventId)->delete();
            DB::table('events')->where('id', $eventId)->delete();
        });
    }
};
