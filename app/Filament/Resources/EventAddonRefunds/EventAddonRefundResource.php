<?php

namespace App\Filament\Resources\EventAddonRefunds;

use App\Filament\Resources\EventAddonRefunds\Pages\ListEventAddonRefunds;
use App\Filament\Resources\ShieldResource;
use App\Modules\Events\Models\EventAddonRefundRequest;
use App\Modules\Events\Services\EventAddonRefunds;
use App\Modules\Identity\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use UnitEnum;

class EventAddonRefundResource extends ShieldResource
{
    protected static ?string $model = EventAddonRefundRequest::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptRefund;

    public static function getNavigationLabel(): string
    {
        return __('event_addons.refunds_title');
    }

    public static function getPluralModelLabel(): string
    {
        return __('event_addons.refunds_title');
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('admin.navigation.finance');
    }

    public static function getAuthorizationResponse(string|UnitEnum $action, ?Model $record = null): Response
    {
        $user = Filament::auth()->user();
        $ability = match (true) {
            $action instanceof BackedEnum => (string) $action->value,
            $action instanceof UnitEnum => $action->name,
            default => $action,
        };
        $permission = Str::studly($ability).':PaymentRefund';

        return $user instanceof User && ($user->isPanelAdministrator() || $user->can($permission))
            ? Response::allow()
            : Response::deny();
    }

    private static function staff(): User
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    public static function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn ($query) => $query->with(['order.booking.customer', 'lines.orderLine.participant.familyMember'])->latest('id'))
            ->columns([
                TextColumn::make('reference')->label(__('admin.fields.reference'))->searchable(),
                TextColumn::make('order.reference')->label(__('event_addons.orders_title')),
                TextColumn::make('order.booking.reference')->label(__('admin.fields.booking')),
                TextColumn::make('order.booking.customer.name')->label(__('admin.fields.customer')),
                TextColumn::make('lines')->label(__('event_addons.participant_roster'))->getStateUsing(fn ($record) => $record->lines->map(fn ($line) => ($line->orderLine?->participant?->familyMember->name ?? '-').' — '.$line->orderLine?->addon_name_snapshot)->all())->listWithLineBreaks()->wrap(),
                TextColumn::make('requested_baisa')->label(__('admin.fields.amount'))->formatStateUsing(fn ($state) => number_format($state / 1000, 3).' OMR'),
                TextColumn::make('status')->label(__('admin.fields.state'))->formatStateUsing(fn ($state) => __('event_addons.statuses.'.$state))->badge(),
                TextColumn::make('reason')->label(__('admin.fields.reason'))->wrap(),
            ])->recordActions([
                Action::make('approve')->label(__('event_addons.approve_refund'))->requiresConfirmation()
                    ->visible(fn (EventAddonRefundRequest $record) => $record->status === 'pending_review' && static::canEdit($record))
                    ->action(fn (EventAddonRefundRequest $record, EventAddonRefunds $refunds) => $refunds->approve($record, self::staff())),
                Action::make('reject')->label(__('event_addons.reject_refund'))->color('danger')->requiresConfirmation()
                    ->visible(fn (EventAddonRefundRequest $record) => $record->status === 'pending_review' && static::canEdit($record))
                    ->action(fn (EventAddonRefundRequest $record, EventAddonRefunds $refunds) => $refunds->reject($record, self::staff())),
                Action::make('confirmManual')->label('تأكيد الاسترداد اليدوي')->requiresConfirmation()
                    ->visible(fn (EventAddonRefundRequest $record) => in_array($record->status, ['manual_required', 'processing'], true) && static::canEdit($record))
                    ->schema([
                        TextInput::make('provider_reference')->label('مرجع الاسترداد لدى المزود')->required()->maxLength(255),
                        FileUpload::make('evidence')->label('دليل الاسترداد')->disk('local')->directory('refund-evidence')->visibility('private')->required()->maxSize(5120),
                    ])
                    ->action(fn (EventAddonRefundRequest $record, EventAddonRefunds $refunds, array $data) => $refunds->confirmManual($record, self::staff(), $data['provider_reference'], $data['evidence'])),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListEventAddonRefunds::route('/')];
    }
}
