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
            $table->date('event_date')->nullable();
        });

        $course = DB::table('events')->where('slug', 'quran-memorization-2027')->first();
        if ($course === null) {
            return;
        }

        // Update only the known superseded sentence, keeping any other edited content.
        $description = $course->description_html === null ? null : str_replace(
            [
                'الأربعاء ٦ يناير ٢٠٢٧م، الموافق ٢٧ رجب ١٤٤٨هـ.',
                'لم تعتمد بعد ساعة بداية الدورة ونهايتها أو آخر موعد للتسجيل.',
            ],
            [
                'الأربعاء ٦ يناير ٢٠٢٧م، الموافق ٢٧ رجب ١٤٤٨هـ، بعد صلاة العصر.',
                'لم يُعتمد توقيت الساعة المحدد لبداية الدورة ونهايتها أو آخر موعد للتسجيل.',
            ],
            $course->description_html,
        );

        DB::table('events')->where('id', $course->id)->update([
            'event_date' => '2027-01-06',
            'schedule_text' => 'الأربعاء ٦ يناير ٢٠٢٧م (٢٧ رجب ١٤٤٨هـ)؛ بعد صلاة العصر.',
            'description_html' => $description,
            'interest_requires_student' => true,
            'interest_minimum_grade' => 7,
            'interest_maximum_grade' => 12,
        ]);
    }

    public function down(): void
    {
        // Do not erase any later administrative edits to the published course.
        Schema::table('events', function (Blueprint $table): void {
            $table->dropColumn('event_date');
        });
    }
};
