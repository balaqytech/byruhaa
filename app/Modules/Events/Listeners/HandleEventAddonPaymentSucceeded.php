<?php

namespace App\Modules\Events\Listeners;

use App\Modules\Events\Services\EventAddonPayments;
use App\Modules\Finance\Data\Payments\PaymentVerificationData;
use App\Modules\Finance\Events\PaymentSucceeded;

class HandleEventAddonPaymentSucceeded
{
    public function __construct(private EventAddonPayments $payments) {}

    public function handle(PaymentSucceeded $event): void
    {
        if ($event->subjectType !== EventAddonPayments::SUBJECT) {
            return;
        }

        $this->payments->confirm(new PaymentVerificationData(
            $event->subjectType, $event->subjectReference, $event->paymentReference,
            $event->amountBaisa, $event->currency, 'paid', $event->providerSessionId,
            $event->providerPaymentId, $event->providerInvoice,
        ));
    }
}
