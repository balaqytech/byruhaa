<?php

namespace App\Filament\Resources\Discounts\Pages;

use App\Filament\Resources\Discounts\DiscountResource;
use App\Modules\Events\Services\EventEditWebhook;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateDiscount extends CreateRecord
{
    protected static string $resource = DiscountResource::class;

    protected ?bool $hasDatabaseTransactions = true;

    protected function handleRecordCreation(array $data): Model
    {
        $webhook = app(EventEditWebhook::class);
        $before = $webhook->captureDiscounts([(int) ($data['event_id'] ?? 0)]);
        $record = parent::handleRecordCreation($data);
        $webhook->publishDiscounts($before);

        return $record;
    }
}
