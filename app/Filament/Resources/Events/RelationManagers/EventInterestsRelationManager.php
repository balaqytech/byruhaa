<?php

namespace App\Filament\Resources\Events\RelationManagers;

use App\Modules\Events\Models\EventInterest;
use App\Modules\Events\Models\EventInterestStudent;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class EventInterestsRelationManager extends RelationManager
{
    protected static string $relationship = 'eventInterests';

    protected static ?string $title = 'المهتمون';

    public function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn (Builder $query) => $query->with('students'))->recordTitleAttribute('id')->columns([
            TextColumn::make('customer.name')->label('العميل')->searchable(),
            TextColumn::make('customer.phone_number')->label('الهاتف')->searchable(),
            TextColumn::make('student_summary')
                ->label('الطلاب والصفوف')
                ->state(fn (EventInterest $record): array => $record->students->map(fn (EventInterestStudent $student): string => $student->student_name.' — الصف '.$student->student_grade)->all())
                ->listWithLineBreaks()->wrap()->placeholder('-'),
            TextColumn::make('student_details')
                ->label('البيانات الإضافية')
                ->state(fn (EventInterest $record): array => $record->students->filter(fn (EventInterestStudent $student): bool => ! empty($student->additional_data))->map(fn (EventInterestStudent $student): string => $student->student_name.': '.json_encode($student->additional_data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))->all())
                ->listWithLineBreaks()->wrap()->placeholder('-'),
            TextColumn::make('status')->label('الحالة')->badge(),
            TextColumn::make('source')->label('المصدر')->badge(),
            TextColumn::make('preferred_contact_channel')->label('قناة التواصل')->placeholder('-'),
            TextColumn::make('last_expressed_at')->label('آخر اهتمام')->dateTime()->sortable(),
        ]);
    }
}
