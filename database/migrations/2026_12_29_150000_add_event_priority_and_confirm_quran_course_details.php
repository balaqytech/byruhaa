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
            $table->unsignedSmallInteger('priority')->default(0);
        });

        $course = DB::table('events')->where('slug', 'quran-memorization-2027')->first();
        if ($course === null) {
            return;
        }

        $description = $course->description_html === null ? null : str_replace(
            [
                'الأربعاء ٦ يناير ٢٠٢٧م، الموافق ٢٧ رجب ١٤٤٨هـ، بعد صلاة العصر.',
                'لم يُعتمد توقيت الساعة المحدد لبداية الدورة ونهايتها أو آخر موعد للتسجيل.',
                'لا يعني أن السعة الصفرية في بيانات النظام أن المقاعد نفدت. لم يُعلن العدد الأقصى للمشاركين أو الخصومات أو سياسة الإلغاء والاسترداد. لم تعتمد أيضًا امتيازات التسجيل المبكر.',
                'أكمل يوم ابنك في بيرحاء (خيارات قيد الدراسة)',
                'من الخيارات الواردة في المسودات:',
                'أسعار الإضافات وتوفرها وآلية حجزها والإشراف على المبيت ورحلة اليوم التالي لم تعتمد بعد؛ لا تُحصّل رسومها ولا تُضاف تلقائيًّا إلى الاهتمام. يُبلّغ ولي الأمر بالتفاصيل المعتمدة في مرحلة لاحقة.',
            ],
            [
                'الأربعاء ٦ يناير ٢٠٢٧م، الموافق ٢٧ رجب ١٤٤٨هـ، من التاسعة ضحى إلى الواحدة ظهرًا.',
                'آخر موعد للتسجيل الفعلي (عند فتحه) الاثنين ٤ يناير الساعة التاسعة صباحًا بتوقيت سلطنة عُمان.',
                'السعة المعتمدة ١٢٠ مقعدًا، ولا خصم على رسوم الدورة. أول ٤٠ مسجّلًا عند فتح التسجيل لهم الأولوية في طرح الأسئلة، لا في الجلوس أو الاستشارة. لا يحجز تسجيل الاهتمام مقعدًا.',
                'أكمل يوم ابنك في بيرحاء (إضافات اختيارية بعد التسجيل)',
                'من الخيارات الاختيارية بعد التسجيل:',
                'لا تُنشر أسعار الإضافات في مرحلة الاهتمام ولا تُحصّل رسومها ولا تُضاف تلقائيًّا إلى الاهتمام. يُسجّل فقط طلب التواصل بشأنها. تُطلب إضافات الدورة وتُدفع بعد فتح التسجيل، وسعة المبيت ٥٠ سريرًا. لا تُعرض المحفظة حتى يتوفر رابطها الآمن.',
            ],
            $course->description_html,
        );

        DB::table('events')->where('id', $course->id)->update([
            'priority' => 100,
            'event_date' => '2027-01-06',
            // App timezone and persisted date-times are UTC; Muscat is UTC+04:00.
            'starts_at' => '2027-01-06 05:00:00',
            'ends_at' => '2027-01-06 09:00:00',
            'schedule_text' => 'الأربعاء ٦ يناير ٢٠٢٧م (٢٧ رجب ١٤٤٨هـ)؛ من التاسعة ضحى إلى الواحدة ظهرًا.',
            'location' => 'مخيم بيرحاء، إبراء، سلطنة عُمان',
            'description_html' => $description,
            'seat_capacity' => 120,
            'price_baisa' => 4900,
            'currency' => 'OMR',
            'enrollment_status' => 'interest_open',
            'interest_requires_student' => true,
            'interest_minimum_grade' => 7,
            'interest_maximum_grade' => 12,
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Retain approved course data and later staff edits.
        Schema::table('events', function (Blueprint $table): void {
            $table->dropColumn('priority');
        });
    }
};
