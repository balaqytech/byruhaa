<?php

namespace App\Filament\Resources\Events\RelationManagers;

use App\Filament\Resources\Events\EventResource;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventAddon;
use App\Modules\Events\Models\EventAddonPolicy;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AddonsRelationManager extends RelationManager
{
    protected static string $relationship = 'addons';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('event_addons.settings_title');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Event && EventResource::canView($ownerRecord);
    }

    public function isReadOnly(): bool
    {
        return ! EventResource::canEdit($this->getOwnerRecord());
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('code')->label(__('event_addons.code'))->required()->maxLength(80)->rules(['alpha_dash:ascii']),
            TextInput::make('name')->label(__('admin.fields.name'))->required()->maxLength(255),
            Textarea::make('description')->label(__('admin.fields.description'))->columnSpanFull(),
            TextInput::make('unit_price_baisa')->label(__('event_addons.unit_price_baisa'))->integer()->minValue(1)->required(),
            TextInput::make('capacity')->label(__('event_addons.capacity'))->integer()->minValue(1)->nullable(),
            TextInput::make('position')->label(__('event_addons.position'))->integer()->minValue(0)->default(0),
            Toggle::make('enabled')->label(__('event_addons.enable'))->default(false),
            Repeater::make('rules')->relationship()->label(__('event_addons.constraints'))->schema([
                Select::make('type')->label(__('event_addons.rule_type'))->options(['requires' => __('event_addons.requires'), 'excludes' => __('event_addons.excludes')])->required(),
                Select::make('related_event_addon_id')->label(__('event_addons.related_addon'))
                    ->options(fn (?Model $record) => EventAddon::query()->where('event_id', $this->getOwnerRecord()->getKey())->pluck('name', 'id')->all())
                    ->required(),
            ])->defaultItems(0)->columnSpanFull(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table->recordTitleAttribute('name')->columns([
            TextColumn::make('name')->label(__('admin.fields.name'))->searchable(),
            TextColumn::make('code')->label(__('event_addons.code'))->copyable(),
            TextColumn::make('unit_price_baisa')->label(__('event_addons.unit_price_baisa'))->sortable(),
            TextColumn::make('capacity')->label(__('event_addons.capacity'))->placeholder('∞'),
            TextColumn::make('enabled')->label(__('event_addons.enable'))->badge(),
        ])->headerActions([
            Action::make('policy')->label(__('event_addons.checkout_policy'))
                ->visible(fn () => EventResource::canEdit($this->getOwnerRecord()))
                ->fillForm(fn (): array => EventAddonPolicy::query()->where('event_id', $this->getOwnerRecord()->getKey())->first()?->only(['enabled', 'sales_close_at', 'refund_close_at', 'checkout_minutes']) ?? ['enabled' => false])
                ->schema([
                    Toggle::make('enabled')->label(__('event_addons.enable')),
                    DateTimePicker::make('sales_close_at')->label(__('event_addons.sales_close_at'))->timezone('Asia/Muscat')->required(),
                    DateTimePicker::make('refund_close_at')->label(__('event_addons.refund_close_at'))->timezone('Asia/Muscat'),
                    TextInput::make('checkout_minutes')->label(__('event_addons.checkout_minutes'))->integer()->minValue(1)->maxValue(1440)->nullable(),
                ])
                ->action(function (array $data): void {
                    abort_unless(EventResource::canEdit($this->getOwnerRecord()), 403);
                    DB::transaction(function () use ($data): void {
                        $event = Event::query()->whereKey($this->getOwnerRecord()->getKey())->lockForUpdate()->firstOrFail();
                        EventAddonPolicy::query()->updateOrCreate(['event_id' => $event->id], $data);
                    });
                }),
            CreateAction::make()->visible(fn () => EventResource::canEdit($this->getOwnerRecord()))
                ->databaseTransaction()
                ->mutateDataUsing(function (array $data): array {
                    abort_unless(EventResource::canEdit($this->getOwnerRecord()), 403);
                    $event = Event::query()->whereKey($this->getOwnerRecord()->getKey())->lockForUpdate()->firstOrFail();

                    return [...$data, 'currency' => $event->currency];
                }),
        ])->recordActions([
            EditAction::make()->visible(fn () => EventResource::canEdit($this->getOwnerRecord()))
                ->databaseTransaction()
                ->mutateDataUsing(function (array $data, EventAddon $record): array {
                    abort_unless(EventResource::canEdit($this->getOwnerRecord()), 403);
                    Event::query()->whereKey($record->event_id)->lockForUpdate()->firstOrFail();
                    $claimed = $record->orderLines()->where('active_claim', true)->count();
                    if (isset($data['capacity']) && $data['capacity'] < $claimed) {
                        throw ValidationException::withMessages(['capacity' => __('event_addons.errors.addon_capacity_unavailable')]);
                    }

                    return $data;
                }),
        ]);
    }
}
