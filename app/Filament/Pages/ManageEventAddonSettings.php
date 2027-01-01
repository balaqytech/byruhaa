<?php

namespace App\Filament\Pages;

use App\Modules\Events\Settings\EventAddonSettings;
use BackedEnum;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class ManageEventAddonSettings extends ShieldSettingsPage
{
    protected static string $settings = EventAddonSettings::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static ?int $navigationSort = 92;

    public static function canAccess(): bool
    {
        return ManageGeneralSettings::canAccess();
    }

    public static function getNavigationLabel(): string
    {
        return __('event_addons.settings_title');
    }

    public function getTitle(): string
    {
        return __('event_addons.settings_title');
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return ManageGeneralSettings::getNavigationGroup();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('event_addons.checkout_policy'))
                ->description(__('event_addons.checkout_policy_help'))
                ->schema([
                    Toggle::make('enabled')->label(__('event_addons.enable')),
                    TextInput::make('checkout_minutes')
                        ->label(__('event_addons.checkout_minutes'))
                        ->integer()->minValue(1)->maxValue(1440)->required(),
                ]),
        ]);
    }
}
