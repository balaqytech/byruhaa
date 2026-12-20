<?php

namespace App\Filament\Resources\Discounts\Pages;

use App\Filament\Resources\Discounts\DiscountResource;
use App\Modules\Events\Models\Discount;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Services\EventEditWebhook;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditDiscount extends EditRecord
{
    protected static string $resource = DiscountResource::class;

    protected ?bool $hasDatabaseTransactions = true;

    /** @var array<int, array{Event, array<string, mixed>}> */
    private array $eventWebhookBeforeDelete = [];

    /** @var array<int, array{Event, array<string, mixed>}> */
    private array $eventWebhookBeforeSave = [];

    protected function beforeValidate(): void
    {
        $record = $this->getRecord();
        if (! $record instanceof Discount) {
            return;
        }

        // Filament may persist a belongs-to association while saving form relationships.
        $current = $record->event_id;
        $eventId = data_get($this->data, 'event_id');
        $this->eventWebhookBeforeSave = app(EventEditWebhook::class)->captureDiscounts([
            $current,
            is_numeric($eventId) ? (int) $eventId : null,
        ]);
    }

    protected function afterSave(): void
    {
        app(EventEditWebhook::class)->publishDiscounts($this->eventWebhookBeforeSave);
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()->databaseTransaction()
                ->before(function (Discount $record): void {
                    $this->eventWebhookBeforeDelete = app(EventEditWebhook::class)->captureDiscounts([$record->event_id]);
                })
                ->after(fn () => app(EventEditWebhook::class)->publishDiscounts($this->eventWebhookBeforeDelete)),
        ];
    }
}
