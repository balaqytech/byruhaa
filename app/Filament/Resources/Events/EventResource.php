<?php

namespace App\Filament\Resources\Events;

use App\Filament\Resources\Events\Pages\CreateEvent;
use App\Filament\Resources\Events\Pages\EditEvent;
use App\Filament\Resources\Events\Pages\ListEvents;
use App\Filament\Resources\Events\Pages\ViewEvent;
use App\Filament\Resources\Events\RelationManagers\BookingsRelationManager;
use App\Filament\Resources\Events\RelationManagers\CouponsRelationManager;
use App\Filament\Resources\Events\RelationManagers\DiscountsRelationManager;
use App\Filament\Resources\Events\RelationManagers\EventInterestsRelationManager;
use App\Filament\Resources\Events\RelationManagers\PaymentPlansRelationManager;
use App\Filament\Resources\Events\Schemas\EventForm;
use App\Filament\Resources\Events\Schemas\EventInfolist;
use App\Filament\Resources\Events\Tables\EventsTable;
use App\Filament\Resources\ShieldResource;
use App\Modules\Events\Models\Event;
use BackedEnum;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Tapp\FilamentAuditing\RelationManagers\AuditsRelationManager;

class EventResource extends ShieldResource
{
    protected static ?string $model = Event::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    public static function form(Schema $schema): Schema
    {
        return EventForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return EventInfolist::configure($schema);
    }

    public static function getModelLabel(): string
    {
        return __('admin.resources.events.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.resources.events.plural_label');
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.resources.events.navigation_label');
    }

    public static function table(Table $table): Table
    {
        return EventsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            DiscountsRelationManager::class,
            RelationManagers\AddonsRelationManager::class,
            RelationManagers\AddonOrdersRelationManager::class,
            CouponsRelationManager::class,
            PaymentPlansRelationManager::class,
            BookingsRelationManager::class,
            EventInterestsRelationManager::class,
            AuditsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEvents::route('/'),
            'create' => CreateEvent::route('/create'),
            'view' => ViewEvent::route('/{record}'),
            'edit' => EditEvent::route('/{record}/edit'),
        ];
    }
}
