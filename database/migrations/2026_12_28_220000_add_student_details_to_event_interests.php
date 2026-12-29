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
            $table->boolean('interest_requires_student')->default(false);
            $table->unsignedTinyInteger('interest_minimum_grade')->nullable();
            $table->unsignedTinyInteger('interest_maximum_grade')->nullable();
            $table->json('interest_extra_fields')->nullable();
        });

        Schema::table('event_interests', function (Blueprint $table): void {
            $table->unsignedInteger('student_data_revision')->default(0);
        });

        Schema::create('event_interest_students', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_interest_id')->constrained()->cascadeOnDelete();
            $table->string('student_name', 255);
            $table->unsignedTinyInteger('student_grade');
            $table->json('additional_data')->nullable();
            $table->string('identity_hash', 64);
            $table->timestamps();
            $table->unique(['event_interest_id', 'identity_hash'], 'event_interest_students_identity_unique');
        });

        // Only the new settings are configured. Do not overwrite any existing course details.
        DB::table('events')->where('slug', 'quran-memorization-2027')->update([
            'interest_requires_student' => true,
            'interest_minimum_grade' => 7,
            'interest_maximum_grade' => 12,
        ]);
    }

    public function down(): void
    {
        if (DB::table('event_interest_students')->exists()) {
            throw new RuntimeException('Cannot roll back interest student storage while student records exist.');
        }

        Schema::dropIfExists('event_interest_students');
        Schema::table('event_interests', function (Blueprint $table): void {
            $table->dropColumn('student_data_revision');
        });
        Schema::table('events', function (Blueprint $table): void {
            $table->dropColumn(['interest_requires_student', 'interest_minimum_grade', 'interest_maximum_grade', 'interest_extra_fields']);
        });
    }
};
