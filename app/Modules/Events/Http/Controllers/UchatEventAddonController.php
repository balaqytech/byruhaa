<?php

namespace App\Modules\Events\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Requests\Integrations\Uchat\UchatRequest;
use App\Modules\Events\Http\Requests\CheckoutEventAddonOrderRequest;
use App\Modules\Events\Http\Requests\EventAddonRefundRequest;
use App\Modules\Events\Http\Requests\UpsertEventAddonCartLineRequest;
use App\Modules\Events\Models\EventAddonOrder;
use App\Modules\Events\Services\EventAddonCheckout;
use App\Modules\Events\Services\EventAddonPayments;
use App\Modules\Events\Services\EventAddonRefunds;
use Illuminate\Http\JsonResponse;

class UchatEventAddonController extends Controller
{
    public function catalog(UchatRequest $request, string $reference, EventAddonCheckout $checkout): JsonResponse
    {
        return response()->json(['data' => $checkout->catalog($checkout->booking($request->customer()->id, $reference))]);
    }

    public function cart(UchatRequest $request, string $reference, EventAddonCheckout $checkout): JsonResponse
    {
        return response()->json(['data' => $checkout->cart($checkout->booking($request->customer()->id, $reference))]);
    }

    public function upsert(UpsertEventAddonCartLineRequest $request, string $reference, EventAddonCheckout $checkout): JsonResponse
    {
        $booking = $checkout->booking($request->customer()->id, $reference);

        return response()->json(['data' => $checkout->add($booking, (int) $request->validated('booking_family_member_id'), (int) $request->validated('addon_id'))]);
    }

    public function remove(UchatRequest $request, string $reference, int $lineId, EventAddonCheckout $checkout): JsonResponse
    {
        return response()->json(['data' => $checkout->remove($checkout->booking($request->customer()->id, $reference), $lineId)]);
    }

    public function reserve(CheckoutEventAddonOrderRequest $request, string $reference, EventAddonCheckout $checkout): JsonResponse
    {
        $booking = $checkout->booking($request->customer()->id, $reference);
        $order = $checkout->reserve($booking, $request->validated('idempotency_key'), (int) $request->validated('cart_revision'), $request->validated('quote_hash'));

        return response()->json(['data' => $checkout->orderData($order)], $order->wasRecentlyCreated ? 201 : 200);
    }

    public function payment(UchatRequest $request, string $reference, EventAddonPayments $payments): JsonResponse
    {
        $order = EventAddonOrder::query()->where('reference', $reference)
            ->whereHas('booking', fn ($query) => $query->where('customer_id', $request->customer()->id))
            ->firstOrFail();
        $payment = $payments->initiate($order);

        return response()->json(['data' => [
            'payment_reference' => $payment->paymentReference,
            'status' => $payment->status,
            'checkout_url' => $payment->checkoutUrl !== '' ? $payment->checkoutUrl : null,
            'amount_baisa' => $payment->amountBaisa,
            'currency' => $payment->currency,
            'expires_at' => $payment->expiresAt?->format(DATE_ATOM),
        ]]);
    }

    public function refund(EventAddonRefundRequest $request, string $reference, EventAddonRefunds $refunds): JsonResponse
    {
        $order = EventAddonOrder::query()->where('reference', $reference)
            ->whereHas('booking', fn ($query) => $query->where('customer_id', $request->customer()->id))
            ->firstOrFail();
        $refund = $refunds->request($order, array_values(array_map('intval', $request->validated('line_ids'))), $request->validated('reason'), $request->validated('idempotency_key'));

        return response()->json(['data' => $refunds->data($refund)], $refund->wasRecentlyCreated ? 201 : 200);
    }

    public function order(UchatRequest $request, string $reference, EventAddonCheckout $checkout): JsonResponse
    {
        $order = EventAddonOrder::query()->where('reference', $reference)
            ->whereHas('booking', fn ($query) => $query->where('customer_id', $request->customer()->id))
            ->firstOrFail();

        return response()->json(['data' => $checkout->orderData($order)]);
    }
}
