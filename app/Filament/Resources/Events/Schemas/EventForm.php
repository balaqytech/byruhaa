<?php

namespace App\Filament\Resources\Events\Schemas;

use App\Enums\EventEnrollmentStatus;
use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventPriceTier;
use App\Support\ContractVariables;
use App\Support\EventInterestFields;
use App\Support\EventLandingPageRegistry;
use App\Support\Money\MoneyFactory;
use App\Support\ParticipantExtraFields;
use Brick\Money\Money;
use Closure;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;

class EventForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Wizard::make([
                    Step::make(__('admin.event_form.steps.basic_information'))
                        ->columns(2)
                        ->schema([
                            TextInput::make('name')
                                ->label(__('admin.fields.name'))
                                ->required()
                                ->maxLength(255)
                                ->live(onBlur: true)
                                ->afterStateUpdated(fn (string $state, callable $set) => $set('slug', Str::slug($state))),
                            TextInput::make('subtitle')
                                ->label('العنوان الفرعي للبطاقة')
                                ->maxLength(255),
                            TextInput::make('slug')
                                ->label(__('admin.fields.slug'))
                                ->required()
                                ->unique(ignoreRecord: true)
                                ->maxLength(255),
                            Select::make('type')
                                ->label(__('admin.fields.type'))
                                ->required()
                                ->options(EventType::class),
                            Select::make('status')
                                ->label(__('admin.fields.status'))
                                ->required()
                                ->options(collect(EventStatus::cases())
                                    ->reject(fn (EventStatus $status): bool => $status === EventStatus::Cancelled)
                                    ->mapWithKeys(fn (EventStatus $status): array => [$status->value => $status->getLabel()])
                                    ->all())
                                ->disabled(fn (?Event $record): bool => $record?->status === EventStatus::Cancelled)
                                ->default(EventStatus::Draft->value),
                            Select::make('enrollment_status')
                                ->label('حالة التسجيل')
                                ->required()
                                ->disabled(fn (?Event $record): bool => $record?->status === EventStatus::Cancelled)
                                ->options(EventEnrollmentStatus::class)
                                ->default(EventEnrollmentStatus::ComingSoon->value),
                            TextInput::make('priority')
                                ->label('أولوية التسويق')
                                ->helperText('كلما ارتفع الرقم زادت الأولوية لدى سلمة. القيمة الافتراضية 0.')
                                ->required()
                                ->integer()
                                ->minValue(0)
                                ->maxValue(1000)
                                ->default(0),
                            Select::make('booking_approval_mode')
                                ->label('اعتماد الحجوزات')
                                ->placeholder('حسب إعداد الموقع')
                                ->options([
                                    'manual' => 'مراجعة يدوية',
                                    'auto' => 'اعتماد تلقائي',
                                ]),
                            Select::make('landing_page_key')
                                ->label(__('admin.fields.landing_page'))
                                ->options(fn (EventLandingPageRegistry $landingPages): array => $landingPages->options())
                                ->placeholder(__('admin.event_form.default_landing_page'))
                                ->helperText(__('admin.event_form.landing_page_help')),
                            TextInput::make('location')
                                ->label(__('admin.fields.location'))
                                ->maxLength(255)
                                ->columnSpanFull(),
                            Textarea::make('excerpt')
                                ->label(__('admin.fields.excerpt'))
                                ->columnSpanFull()
                                ->maxLength(500),
                            TagsInput::make('card_topics')
                                ->label('وسوم البطاقة')
                                ->helperText('تظهر أعلى البطاقة، وبحد أقصى ثلاثة وسوم.')
                                ->rules(['array', 'max:3'])
                                ->nestedRecursiveRules(['string', 'max:50'])
                                ->columnSpanFull(),
                            TextInput::make('schedule_text')
                                ->label('نص الموعد والمدة للبطاقة')
                                ->helperText('نص تسويقي مستقل يظهر في البطاقة، مثل: من الخميس عصرًا إلى السبت عصرًا · ٤٨ ساعة.')
                                ->maxLength(255)
                                ->columnSpanFull(),
                            RichEditor::make('description_html')
                                ->label(__('admin.fields.description'))
                                ->columnSpanFull(),
                        ]),
                    Step::make(__('admin.event_form.steps.capacity_pricing'))
                        ->columns(2)
                        ->schema([
                            TextInput::make('seat_capacity')
                                ->label(__('admin.fields.seat_capacity'))
                                ->required()
                                ->numeric()
                                ->minValue(1),
                            TextInput::make('price')
                                ->label(__('admin.fields.price'))
                                ->required()
                                ->rules(['regex:/^\d+(\.\d{1,3})?$/'])
                                ->default('0.000')
                                ->formatStateUsing(fn (mixed $state, ?Event $record): ?string => self::moneyInputState($state ?? $record?->price))
                                ->suffix('OMR'),
                            TextInput::make('currency')
                                ->label(__('admin.fields.currency'))
                                ->required()
                                ->default('OMR')
                                ->maxLength(3),
                            TextInput::make('minimum_age')
                                ->label(__('admin.fields.minimum_age'))
                                ->required()
                                ->numeric()
                                ->minValue(1)
                                ->default(9),
                            TextInput::make('maximum_age')
                                ->label(__('admin.fields.maximum_age'))
                                ->required()
                                ->numeric()
                                ->minValue(1)
                                ->default(16),
                            DatePicker::make('event_date')
                                ->label('تاريخ الفعالية')
                                ->helperText('يمكن تحديد التاريخ حتى لو لم تعتمد ساعة بدء الفعالية.'),
                            DateTimePicker::make('starts_at')
                                ->label(__('admin.fields.starts_at')),
                            DateTimePicker::make('ends_at')
                                ->label(__('admin.fields.ends_at')),
                            Repeater::make('priceTiers')
                                ->relationship('priceTiers')
                                ->orderColumn('position')
                                ->label(__('admin.fields.price_tiers'))
                                ->helperText(__('admin.event_form.price_tiers_help'))
                                ->schema([
                                    TextInput::make('name')
                                        ->label(__('admin.fields.name'))
                                        ->required()
                                        ->maxLength(255),
                                    TextInput::make('seat_capacity')
                                        ->label(__('admin.fields.tier_seat_capacity'))
                                        ->required()
                                        ->numeric()
                                        ->minValue(1),
                                    TextInput::make('price')
                                        ->label(__('admin.fields.tier_price'))
                                        ->required()
                                        ->rules([
                                            'regex:/^\d+(\.\d{1,3})?$/',
                                            fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                                $basePrice = $get('../../price');

                                                if (blank($basePrice) || blank($value)) {
                                                    return;
                                                }

                                                $basePriceBaisa = $basePrice instanceof Money
                                                    ? MoneyFactory::toMinor($basePrice)
                                                    : MoneyFactory::decimalStringToMinorUnits((string) $basePrice, 'OMR');
                                                $tierPriceBaisa = $value instanceof Money
                                                    ? MoneyFactory::toMinor($value)
                                                    : MoneyFactory::decimalStringToMinorUnits((string) $value, 'OMR');

                                                if ($tierPriceBaisa > $basePriceBaisa) {
                                                    $fail(__('ui.messages.price_tier_price_above_base'));
                                                }
                                            },
                                        ])
                                        ->formatStateUsing(fn (mixed $state, ?EventPriceTier $record): ?string => self::moneyInputState($state ?? $record?->price))
                                        ->suffix('OMR'),
                                    Toggle::make('is_active')
                                        ->label(__('admin.fields.is_active'))
                                        ->default(true),
                                ])
                                ->defaultItems(0)
                                ->columns(2)
                                ->collapsible()
                                ->reorderable()
                                ->itemLabel(fn (array $state): ?string => $state['name'] ?? null)
                                ->addActionLabel(__('admin.actions.add_price_tier'))
                                ->columnSpanFull(),
                        ]),
                    Step::make(__('admin.event_form.steps.contract_terms'))
                        ->schema([
                            Select::make('requires_contract')
                                ->label('هل يتطلب الحجز عقدًا؟')
                                ->options([1 => 'نعم', 0 => 'لا'])
                                ->placeholder('لم يُحسم بعد')
                                ->helperText('لا يمكن الحجز حتى يحدد اشتراط العقد، ويكتمل نصه إن كان مطلوبًا.'),
                            RichEditor::make('contract_terms_html')
                                ->label(__('admin.fields.contract_terms'))
                                ->mergeTags(ContractVariables::mergeTagLabels())
                                ->activePanel('mergeTags')
                                ->columnSpanFull(),
                        ]),
                    Step::make(__('admin.event_form.steps.participant_fields'))
                        ->schema([
                            Toggle::make('interest_requires_student')
                                ->label('طلب اسم الطالب والصف عند إبداء الاهتمام')
                                ->helperText('لا ينشئ حجزاً أو التزاماً بالدفع.')
                                ->default(true),
                            TextInput::make('interest_minimum_grade')
                                ->label('أدنى صف للاهتمام')->integer()->minValue(1)->maxValue(12)
                                ->lte('interest_maximum_grade'),
                            TextInput::make('interest_maximum_grade')
                                ->label('أعلى صف للاهتمام')->integer()->minValue(1)->maxValue(12)
                                ->gte('interest_minimum_grade'),
                            Repeater::make('interest_extra_fields')
                                ->label('حقول إضافية لإبداء الاهتمام')
                                ->helperText('حدد فقط البيانات الضرورية للفعالية، دون بيانات حساسة أو وثائق.')
                                ->schema([
                                    TextInput::make('key')->label('المفتاح')->required()->distinct()->maxLength(40)
                                        ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                            if (! is_string($value) || ! EventInterestFields::isSafeKey($value)) {
                                                $fail('مفتاح غير مسموح.');
                                            }
                                        }),
                                    TextInput::make('label')->label('العنوان')->required()->maxLength(255),
                                    Select::make('type')->label('النوع')->options(EventInterestFields::typeOptions())->default('text')->live()->required(),
                                    Toggle::make('required')->label('إلزامي')->default(false),
                                    TagsInput::make('options')->label('الخيارات')->visible(fn (Get $get): bool => $get('type') === 'select')->required(fn (Get $get): bool => $get('type') === 'select'),
                                ])->defaultItems(0)->maxItems(10)->columns(2)->collapsible()->columnSpanFull(),
                            Repeater::make('participant_extra_fields')
                                ->label(__('admin.participant_extra_fields.heading'))
                                ->schema([
                                    TextInput::make('key')
                                        ->label(__('admin.participant_extra_fields.key'))
                                        ->required()
                                        ->rules(['regex:/^[A-Za-z][A-Za-z0-9_]*$/'])
                                        ->maxLength(80),
                                    TextInput::make('label')
                                        ->label(__('admin.participant_extra_fields.label'))
                                        ->required()
                                        ->maxLength(255),
                                    Select::make('type')
                                        ->label(__('admin.participant_extra_fields.type'))
                                        ->options(ParticipantExtraFields::typeOptions())
                                        ->default('text')
                                        ->live()
                                        ->required(),
                                    Toggle::make('required')
                                        ->label(__('admin.participant_extra_fields.required'))
                                        ->default(false),
                                    Textarea::make('options')
                                        ->label(__('admin.participant_extra_fields.options'))
                                        ->helperText(__('admin.participant_extra_fields.options_help'))
                                        ->visible(fn (Get $get): bool => in_array($get('type'), ['select', 'radio'], true))
                                        ->required(fn (Get $get): bool => in_array($get('type'), ['select', 'radio'], true))
                                        ->columnSpanFull(),
                                    TextInput::make('placeholder')
                                        ->label(__('admin.participant_extra_fields.placeholder'))
                                        ->maxLength(255),
                                    Textarea::make('help_text')
                                        ->label(__('admin.participant_extra_fields.help_text'))
                                        ->maxLength(500)
                                        ->columnSpanFull(),
                                ])
                                ->defaultItems(0)
                                ->columns(2)
                                ->collapsible()
                                ->itemLabel(fn (array $state): ?string => $state['label'] ?? $state['key'] ?? null)
                                ->columnSpanFull(),
                        ]),
                ])
                    ->columnSpanFull()
                    ->skippable(),
            ]);
    }

    private static function moneyInputState(mixed $state): ?string
    {
        if ($state instanceof Money) {
            return MoneyFactory::formatMoneyAmount($state);
        }

        return blank($state) ? null : (string) $state;
    }
}
