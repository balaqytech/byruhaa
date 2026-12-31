<?php

namespace App\Filament\Resources\Events\RelationManagers;

use App\Filament\Resources\Events\EventResource;
use App\Modules\Events\Models\Event;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class AddonOrdersRelationManager extends RelationManager
{
    protected static string $relationship = 'addonOrders';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('event_addons.orders_title');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Event && EventResource::canView($ownerRecord);
    }

    public function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn ($query) => $query->with(['booking', 'lines.participant.familyMember']))->columns([
            TextColumn::make('reference')->label(__('admin.fields.reference'))->searchable(),
            TextColumn::make('booking.reference')->label(__('admin.fields.booking')),
            TextColumn::make('status')->label(__('admin.fields.state'))->badge(),
            TextColumn::make('total_baisa')->label(__('admin.fields.amount'))->formatStateUsing(fn ($state) => number_format($state / 1000, 3).' OMR'),
            TextColumn::make('lines')->label(__('event_addons.participant_roster'))->getStateUsing(fn ($record) => $record->lines->map(fn ($line) => ($line->participant?->familyMember->name ?? '-').' — '.$line->addon_name_snapshot.' ('.$line->status.')')->all())->listWithLineBreaks()->wrap(),
            TextColumn::make('expires_at')->label(__('event_addons.expires_at'))->dateTime(),
        ]);
    }
}
