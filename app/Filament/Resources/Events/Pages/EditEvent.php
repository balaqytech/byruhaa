<?php

namespace App\Filament\Resources\Events\Pages;

use App\Filament\Resources\Events\Actions\CancelEventAction;
use App\Filament\Resources\Events\EventResource;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Services\EventEditWebhook;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditEvent extends EditRecord
{
    protected static string $resource = EventResource::class;

    protected ?bool $hasDatabaseTransactions = true;

    /** @var array<string, mixed>|null */
    private ?array $eventWebhookBefore = null;

    protected function beforeSave(): void
    {
        $record = $this->getRecord();
        if ($record instanceof Event) {
            $this->eventWebhookBefore = app(EventEditWebhook::class)->capture($record);
        }
    }

    protected function afterSave(): void
    {
        $record = $this->getRecord();
        if ($record instanceof Event) {
            app(EventEditWebhook::class)->publish($record, $this->eventWebhookBefore);
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
            CancelEventAction::make(),
            CancelEventAction::retry(),
        ];
    }

    protected function getAllRelationManagers(): array
    {
        return [];
    }
}
