<?php

namespace App\Modules\Finance\Models;

use App\Casts\MoneyBaisaCast;
use App\Enums\PaymentProvider;
use App\Enums\PaymentRefundState;
use App\Enums\PaymentState;
use App\Models\WebhookDelivery;
use App\Modules\Affiliates\Models\AffiliateCommission;
use App\Modules\Events\Models\BookingInstallment;
use App\Modules\Events\Models\BookingSeatAllocation;
use App\Support\HumanReference;
use App\Support\Money\MoneyFactory;
use Brick\Money\Money;
use Database\Factories\PaymentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $booking_installment_id
 * @property string|null $subject_type
 * @property string|null $subject_reference
 * @property PaymentProvider $provider
 * @property string $reference
 * @property int $amount_baisa
 * @property string $currency
 * @property-read Money $amount
 * @property PaymentState $state
 * @property string|null $provider_session_id
 * @property string|null $provider_payment_id
 * @property string|null $provider_invoice
 * @property string|null $provider_payment_status
 * @property string|null $checkout_url
 * @property array<string, mixed>|null $request_payload
 * @property array<string, mixed>|null $response_payload
 * @property Carbon|null $verified_at
 * @property Carbon|null $paid_at
 * @property-read int $refundable_amount_baisa
 */
#[Fillable(['booking_installment_id', 'subject_type', 'subject_reference', 'provider', 'reference', 'amount', 'amount_baisa', 'currency', 'state', 'provider_session_id', 'provider_payment_id', 'provider_invoice', 'provider_payment_status', 'checkout_url', 'request_payload', 'response_payload', 'verified_at', 'paid_at'])]
class Payment extends Model
{
    /** @use HasFactory<PaymentFactory> */
    use HasFactory;

    protected static function newFactory(): PaymentFactory
    {
        return PaymentFactory::new();
    }

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'provider' => 'thawani',
        'currency' => 'OMR',
        'state' => 'pending',
    ];

    protected static function booted(): void
    {
        static::creating(function (Payment $payment): void {
            $payment->reference ??= HumanReference::next('payment');
        });
    }

    /**
     * @return BelongsTo<BookingInstallment, $this>
     */
    public function bookingInstallment(): BelongsTo
    {
        return $this->belongsTo(BookingInstallment::class);
    }

    /**
     * @return MorphOne<LedgerTransaction, $this>
     */
    public function ledgerTransaction(): MorphOne
    {
        return $this->morphOne(LedgerTransaction::class, 'source');
    }

    /**
     * @return MorphMany<WebhookDelivery, $this>
     */
    public function webhookDeliveries(): MorphMany
    {
        return $this->morphMany(WebhookDelivery::class, 'webhookable');
    }

    /**
     * @return HasOne<AffiliateCommission, $this>
     */
    public function affiliateCommission(): HasOne
    {
        return $this->hasOne(AffiliateCommission::class);
    }

    /**
     * @return HasOne<BookingSeatAllocation, $this>
     */
    public function seatAllocation(): HasOne
    {
        return $this->hasOne(BookingSeatAllocation::class);
    }

    /**
     * @return HasMany<PaymentRefund, $this>
     */
    public function refunds(): HasMany
    {
        return $this->hasMany(PaymentRefund::class);
    }

    /**
     * Preserve the last verification response and the successful gateway cancellation receipt.
     *
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    public function checkoutCancellationPayload(array $response): array
    {
        return array_replace($this->response_payload ?? [], [
            'checkout_cancellation' => [
                'session_id' => $this->provider_session_id,
                'response' => $response,
            ],
        ]);
    }

    public function refundableAmountBaisa(): int
    {
        if (! in_array($this->state, [PaymentState::Paid, PaymentState::PartiallyRefunded], true)) {
            return 0;
        }

        $reservedRefundBaisa = (int) ($this->relationLoaded('refunds')
            ? $this->refunds
                ->filter(fn (PaymentRefund $refund): bool => in_array($refund->state, [PaymentRefundState::Pending, PaymentRefundState::Succeeded, PaymentRefundState::ManualRequired], true))
                ->sum('amount_baisa')
            : $this->refunds()
                ->whereIn('state', [PaymentRefundState::Pending->value, PaymentRefundState::Succeeded->value, PaymentRefundState::ManualRequired->value])
                ->sum('amount_baisa'));

        $refundableAmount = $this->amount->minus(
            MoneyFactory::fromMinor($reservedRefundBaisa, $this->currency),
        );

        if ($refundableAmount->isNegative()) {
            return 0;
        }

        return MoneyFactory::toMinor($refundableAmount);
    }

    public function isRefundable(): bool
    {
        return $this->refundableAmountBaisa() > 0;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => MoneyBaisaCast::of('amount_baisa'),
            'amount_baisa' => 'integer',
            'provider' => PaymentProvider::class,
            'state' => PaymentState::class,
            'request_payload' => 'array',
            'response_payload' => 'array',
            'verified_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }
}
