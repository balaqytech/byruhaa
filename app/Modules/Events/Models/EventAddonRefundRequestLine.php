<?php

namespace App\Modules\Events\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventAddonRefundRequestLine extends Model
{
    protected $fillable = ['event_addon_refund_request_id', 'event_addon_order_line_id', 'requested_baisa', 'refunded_baisa'];

    protected $attributes = ['refunded_baisa' => 0];

    protected function casts(): array
    {
        return ['requested_baisa' => 'integer', 'refunded_baisa' => 'integer'];
    }

    /** @return BelongsTo<EventAddonRefundRequest, $this> */
    public function refund(): BelongsTo
    {
        return $this->belongsTo(EventAddonRefundRequest::class, 'event_addon_refund_request_id');
    }

    /** @return BelongsTo<EventAddonOrderLine, $this> */
    public function orderLine(): BelongsTo
    {
        return $this->belongsTo(EventAddonOrderLine::class, 'event_addon_order_line_id');
    }
}
