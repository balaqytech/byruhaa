<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $course = DB::table('events')->where('slug', 'quran-memorization-2027')->first();
        if ($course === null) {
            return;
        }

        // Staff must explicitly enable both the global switch and this event's policy.
        DB::table('event_addon_policies')->insertOrIgnore([
            'event_id' => $course->id, 'enabled' => false,
            'sales_close_at' => '2027-01-04 05:00:00',
            'refund_close_at' => null, 'checkout_minutes' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $items = [
            ['snack', 'وجبة خفيفة', 2900, null],
            ['wednesday-lunch', 'غداء الأربعاء', 4900, null],
            ['thursday-lunch', 'غداء الخميس', 4900, null],
            ['supper', 'وجبة العشاء', 4900, null],
            ['overnight', 'المبيت', 4900, 50],
            ['ibra-trip', 'رحلة إبراء (تشمل فطور الخميس)', 14900, null],
            ['thursday-breakfast', 'فطور الخميس للمبيت دون الرحلة', 2900, null],
        ];

        foreach ($items as $position => [$code, $name, $price, $capacity]) {
            DB::table('event_addons')->insertOrIgnore([
                'event_id' => $course->id, 'code' => $code, 'name' => $name,
                'unit_price_baisa' => $price, 'currency' => 'OMR',
                'capacity' => $capacity, 'enabled' => true, 'position' => $position,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $ids = DB::table('event_addons')->where('event_id', $course->id)->pluck('id', 'code');
        DB::table('event_addon_rules')->insertOrIgnore([
            ['event_addon_id' => $ids['thursday-breakfast'], 'related_event_addon_id' => $ids['overnight'], 'type' => 'requires', 'created_at' => now(), 'updated_at' => now()],
            ['event_addon_id' => $ids['thursday-breakfast'], 'related_event_addon_id' => $ids['ibra-trip'], 'type' => 'excludes', 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    public function down(): void
    {
        // Preserve staff edits and any financial records. Schema rollback remains separately controlled.
    }
};
