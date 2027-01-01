<?php

namespace App\Console\Commands;

use App\Enums\PaymentProvider;
use App\Enums\PaymentState;
use App\Modules\Events\Models\Booking;
use App\Modules\Events\Models\EventAddonOrder;
use App\Modules\Events\Models\EventAddonRefundRequest;
use App\Modules\Events\Models\EventInterest;
use App\Modules\Finance\Contracts\PaymentGateway;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\Wallet;
use App\Modules\Finance\Models\WalletTopUp;
use App\Modules\Finance\Services\Payments\PaymentGatewayManager;
use App\Modules\Identity\Models\Customer;
use App\Modules\Identity\Models\MinorProfile;
use App\Modules\Store\Models\Order;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class PurgeCustomerData extends Command
{
    protected $signature = 'customers:purge {customer : Customer ID} {--dry-run : Preview the cleanup} {--apply : Apply the entire cleanup after reviewing the preview} {--close-unpaid-checkouts : Verify and close unpaid Thawani sessions without deleting records}';

    protected $description = 'Purge an entire customer account only when no confirmed or unresolved financial activity exists';

    public function handle(PaymentGatewayManager $gateways): int
    {
        $id = filter_var($this->argument('customer'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || count(array_filter([$this->option('dry-run'), $this->option('apply'), $this->option('close-unpaid-checkouts')])) > 1) {
            $this->error('Provide a positive customer ID and use only one of --dry-run, --apply or --close-unpaid-checkouts.');

            return self::INVALID;
        }

        $apply = (bool) $this->option('apply');
        $close = (bool) $this->option('close-unpaid-checkouts');
        if (($apply || $close) && app()->isProduction() && ! app()->isDownForMaintenance()) {
            $this->error('Put the application in maintenance mode and stop payment and webhook workers before closing checkouts or applying a purge.');

            return self::FAILURE;
        }

        $files = [];
        $result = DB::transaction(function () use ($id, $apply, $close, $gateways, &$files): int {
            $files = [];
            $customer = Customer::query()->lockForUpdate()->find($id);
            if ($customer === null) {
                $this->error('Customer not found.');

                return self::FAILURE;
            }

            $familyIds = DB::table('family_members')->where('customer_id', $id)->lockForUpdate()->pluck('id');
            $minors = MinorProfile::query()->whereIn('family_member_id', $familyIds)->lockForUpdate()->get();
            $minorIds = $minors->modelKeys();
            $bookings = Booking::query()->where('customer_id', $id)->lockForUpdate()->get();
            $bookingIds = $bookings->modelKeys();
            $orders = Order::query()->where(fn ($query) => $query->where('customer_id', $id)->orWhereIn('minor_profile_id', $minorIds))->lockForUpdate()->get();
            $wallets = Wallet::query()->whereIn('minor_profile_id', $minorIds)->lockForUpdate()->get();
            $walletIds = $wallets->modelKeys();
            $topUps = WalletTopUp::query()->whereIn('wallet_id', $walletIds)->lockForUpdate()->get();
            $installments = DB::table('booking_installments')->whereIn('booking_payment_schedule_id', DB::table('booking_payment_schedules')->whereIn('booking_id', $bookingIds)->select('id'))->lockForUpdate()->get();
            $installmentIds = $installments->pluck('id');
            $addonOrders = EventAddonOrder::query()->whereIn('booking_id', $bookingIds)->lockForUpdate()->get();
            $payments = Payment::query()->where(function ($query) use ($installmentIds, $orders, $topUps, $addonOrders) {
                $query->whereIn('booking_installment_id', $installmentIds)
                    ->orWhere(fn ($query) => $query->where('subject_type', 'store_order')->whereIn('subject_reference', $orders->pluck('reference')))
                    ->orWhere(fn ($query) => $query->where('subject_type', 'event_addon_order')->whereIn('subject_reference', $addonOrders->pluck('reference')))
                    ->orWhere(fn ($query) => $query->where('subject_type', 'wallet_topup')->whereIn('subject_reference', $topUps->pluck('reference')))
                    ->orWhereIn('id', $topUps->pluck('payment_id')->filter());
            })->lockForUpdate()->get();

            $blockers = [];
            $checkouts = [];
            $topUpReferences = $topUps->pluck('reference');
            $orderReferences = $orders->pluck('reference');
            $addonReferences = $addonOrders->pluck('reference');
            foreach ($payments as $payment) {
                if (($payment->subject_type === 'wallet_topup' && ! $topUpReferences->contains($payment->subject_reference))
                    || ($payment->subject_type === 'store_order' && ! $orderReferences->contains($payment->subject_reference))
                    || ($payment->subject_type === 'event_addon_order' && ! $addonReferences->contains($payment->subject_reference))
                    || ($payment->subject_type !== null && ! in_array($payment->subject_type, ['wallet_topup', 'store_order', 'event_addon_order'], true))) {
                    $blockers[] = ['Payment', $payment->id, 'Payment linked to an unrelated subject'];
                }
                if ($payment->booking_installment_id !== null && ! $installmentIds->contains($payment->booking_installment_id)) {
                    $blockers[] = ['Payment', $payment->id, 'Payment shared with another booking'];
                }
                if ($reason = $this->paymentBlocker($payment)) {
                    if ($close && $this->canCloseCheckout($payment, $reason)) {
                        $checkouts[] = $payment;
                    } else {
                        $blockers[] = ['Payment', $payment->id, $reason];
                    }
                }
            }

            foreach ($addonOrders as $addonOrder) {
                if ($addonOrder->paid_at !== null || ! in_array($addonOrder->status, ['expired', 'cancelled', 'pending_payment'], true)
                    || $this->accountingLinked($addonOrder, 'event_addon_order')
                    || EventAddonRefundRequest::query()->where('event_addon_order_id', $addonOrder->id)->exists()) {
                    $blockers[] = ['Event add-on order', $addonOrder->id, 'Confirmed, unresolved or financial add-on history'];
                }
            }

            foreach ($installments as $installment) {
                if ($installment->state === 'paid' || $installment->paid_at !== null) {
                    $blockers[] = ['Installment', $installment->id, 'Confirmed installment'];
                }
            }

            foreach ($bookings as $booking) {
                if ($this->accountingLinked($booking, 'booking')
                    || DB::table('booking_seat_allocations')->where('booking_id', $booking->id)->where('state', 'reserved')->exists()
                    || DB::table('affiliate_commissions')->where('booking_id', $booking->id)->exists()) {
                    $blockers[] = ['Booking', $booking->id, 'Confirmed seat, accounting or commission history'];
                }
            }

            foreach ($orders as $order) {
                if (($order->minor_profile_id !== null && ! in_array($order->minor_profile_id, $minorIds, true))
                    || ($order->getAttribute('customer_id') !== null && (int) $order->getAttribute('customer_id') !== $id)
                    || $order->paid_at !== null || $order->payment_reference !== null
                    || ! in_array($order->status->getValue(), ['pending_payment', 'cancelled', 'expired', 'rejected'], true)
                    || $this->accountingLinked($order, 'store_order')
                    || $order->refundRequests()->exists()
                    || DB::table('wallet_movements')->where('order_reference', $order->reference)->exists()
                    || DB::table('wallet_purchase_allocations')->where('order_reference', $order->reference)->exists()
                    || DB::table('wallet_settlements')->where('order_reference', $order->reference)->exists()) {
                    $blockers[] = ['Store order', $order->id, 'Payment, fulfillment, refund or accounting history'];
                }
            }

            $reservationIds = DB::table('store_order_inventory_reservations')->whereIn('order_id', $orders->modelKeys())->pluck('reservation_id');
            $reservations = DB::table('store_inventory_reservations')->whereIn('id', $reservationIds)->lockForUpdate()->get();
            if ($reservations->contains(fn ($reservation) => $reservation->status === 'consumed' || $reservation->consumed_at !== null)
                || DB::table('store_order_inventory_reservations')->whereIn('reservation_id', $reservationIds)->whereNotIn('order_id', $orders->modelKeys())->exists()) {
                $blockers[] = ['Inventory reservations', $id, 'Consumed or shared reservation'];
            }

            foreach ($wallets as $wallet) {
                if ($wallet->balance_baisa !== 0 || $this->accountingLinked($wallet, 'wallet')
                    || $wallet->movements()->exists() || $wallet->purchaseAllocations()->exists()
                    || $wallet->settlements()->exists() || $wallet->withdrawalRequests()->exists()) {
                    $blockers[] = ['Wallet', $wallet->id, 'Wallet balance or financial history'];
                }
            }
            foreach ($topUps as $topUp) {
                if ($topUp->status !== 'pending' || $topUp->credited_at !== null || $this->accountingLinked($topUp, 'wallet_topup')) {
                    $blockers[] = ['Wallet top-up', $topUp->id, 'Confirmed or refunded top-up'];
                }
            }

            if ($this->accountingLinked($customer, 'customer')
                || DB::table('wallet_withdrawal_requests')->where('guardian_customer_id', $id)->exists()
                || DB::table('store_order_refund_requests')->where('customer_id', $id)->exists()
                || DB::table('booking_family_members')->whereIn('family_member_id', $familyIds)->whereNotIn('booking_id', $bookingIds)->exists()
                || DB::table('booking_family_members')->whereIn('booking_id', $bookingIds)->whereNotIn('family_member_id', $familyIds)->exists()) {
                $blockers[] = ['Customer', $id, 'Financial history or shared family records'];
            }

            if ($blockers !== []) {
                $this->table(['Record', 'ID', 'Blocker'], $blockers);
                $this->error('Purge blocked. No records changed.');

                return self::FAILURE;
            }

            if ($close) {
                return $this->closeUnpaidCheckouts($checkouts, $gateways);
            }

            $contracts = DB::table('event_contracts')->whereIn('booking_family_member_id', DB::table('booking_family_members')->whereIn('booking_id', $bookingIds)->select('id'))->lockForUpdate()->get();
            foreach ($contracts as $contract) {
                if ($contract->signature_path !== null && $contract->signature_path !== 'contracts/signatures/'.$contract->id.'.png') {
                    $this->error('Purge blocked: unexpected private signature path. No records changed.');

                    return self::FAILURE;
                }
            }
            foreach ($minors as $minor) {
                if ($minor->avatar_path !== null && ! preg_match('~^minor-avatars/'.(int) $minor->id.'/[a-f0-9-]+\.(jpg|png|webp)$~D', $minor->avatar_path)) {
                    $this->error('Purge blocked: unexpected private avatar path. No records changed.');

                    return self::FAILURE;
                }
            }
            $rows = [
                ['Customer', 1], ['Family members', $familyIds->count()], ['Minor profiles', $minors->count()],
                ['Bookings', $bookings->count()], ['Contracts', $contracts->count()], ['Installments', $installments->count()],
                ['Store orders', $orders->count()], ['Event add-on orders', $addonOrders->count()], ['Unconfirmed payments', $payments->count()], ['Wallets', $wallets->count()],
                ['Wallet top-ups', $topUps->count()],
                ['Carts', DB::table('store_carts')->where(fn ($query) => $query->where('customer_id', $id)->orWhereIn('minor_profile_id', $minorIds))->count()],
                ['Event interests', DB::table('event_interests')->where('customer_id', $id)->count()],
                ['Private files', $contracts->whereNotNull('signature_path')->count() + $minors->whereNotNull('avatar_path')->count()],
            ];
            $this->table(['Record', 'Count to purge'], $rows);
            if (! $apply) {
                $this->info('Dry run. No records changed.');

                return self::SUCCESS;
            }

            // Remove only files owned by these records, after the database transaction commits.
            foreach ($contracts as $contract) {
                if ($contract->signature_path === 'contracts/signatures/'.$contract->id.'.png') {
                    $files[] = $contract->signature_path;
                }
            }
            foreach ($minors as $minor) {
                if ($minor->avatar_path !== null) {
                    $files[] = $minor->avatar_path;
                }
            }

            $interests = EventInterest::query()->where('customer_id', $id)->get();
            foreach ([$customer, ...$bookings, ...$orders, ...$addonOrders, ...$payments, ...$minors, ...$wallets, ...$topUps, ...$interests] as $record) {
                $this->deleteDeliveryRecords($record);
            }
            foreach ([$customer, ...$minors] as $account) {
                $types = [$account->getMorphClass(), $account::class];
                DB::table('notifications')->whereIn('notifiable_type', $types)->where('notifiable_id', $account->getKey())->delete();
                DB::table('push_subscriptions')->whereIn('subscribable_type', $types)->where('subscribable_id', $account->getKey())->delete();
            }

            DB::table('store_carts')->where(fn ($query) => $query->where('customer_id', $id)->orWhereIn('minor_profile_id', $minorIds))->delete();
            DB::table('wallet_top_ups')->whereIn('id', $topUps->modelKeys())->delete();
            DB::table('wallets')->whereIn('id', $walletIds)->delete();
            DB::table('payments')->whereIn('id', $payments->modelKeys())->delete();
            DB::table('store_orders')->whereIn('id', $orders->modelKeys())->delete();
            DB::table('store_inventory_reservations')->whereIn('id', $reservationIds)->delete();
            DB::table('bookings')->whereIn('id', $bookingIds)->delete();
            DB::table('minor_profiles')->whereIn('id', $minorIds)->delete();
            if ($customer->email !== null
                && ! DB::table('users')->where('email', $customer->email)->exists()
                && ! DB::table('affiliates')->where('email', $customer->email)->exists()
                && ! Customer::query()->where('email', $customer->email)->whereKeyNot($customer->id)->exists()) {
                DB::table(config('auth.passwords.customers.table', 'password_reset_tokens'))->where('email', $customer->email)->delete();
            }
            $customer->delete();

            return self::SUCCESS;
        }, $close ? 1 : 3);

        if ($apply && $result === self::SUCCESS) {
            if ($files !== [] && ! Storage::disk('local')->delete(array_unique($files))) {
                $this->error('Database cleanup committed, but some private files could not be removed.');

                return self::FAILURE;
            }
            $this->info('Customer and associated operational records purged.');
        }

        return $result;
    }

    private function paymentBlocker(Payment $payment): ?string
    {
        if (in_array($payment->state, [PaymentState::Paid, PaymentState::PartiallyRefunded, PaymentState::Refunded], true)
            || $payment->paid_at !== null || strtolower((string) $payment->provider_payment_status) === 'paid'
            || strtolower((string) data_get($payment->response_payload, 'data.payment_status')) === 'paid'
            || $payment->refunds()->exists() || $this->accountingLinked($payment, 'payment')) {
            return 'Confirmed payment, refund or accounting history';
        }

        // A pending/failed local row is not evidence that a remote checkout cannot still be paid.
        if ($payment->provider_session_id !== null && Payment::query()->where('provider', $payment->provider->value)
            ->where('provider_session_id', $payment->provider_session_id)->whereKeyNot($payment->id)->exists()) {
            return 'Checkout session shared with another payment';
        }
        if (DB::table('thawani_webhook_events')->where(function ($query) use ($payment) {
            $query->where('payment_id', $payment->id)->orWhere('client_reference_id', $payment->reference);
            if ($payment->provider_session_id !== null) {
                $query->orWhere('provider_session_id', $payment->provider_session_id);
            }
        })->whereIn('status', ['received', 'failed', 'rejected', 'unmatched'])->exists()) {
            return 'Unresolved payment callback; reconcile first';
        }
        if ($payment->provider_payment_id !== null
            || $payment->provider_payment_status !== null && ! in_array($payment->provider_payment_status, ['cancelled', 'canceled', 'expired'], true)) {
            return 'Unresolved payment attempt; reconcile or cancel first';
        }
        if ($payment->provider_session_id !== null || $payment->request_payload !== null || $payment->checkout_url !== null || $payment->provider_invoice !== null) {
            if (! $this->hasClosedCheckoutEvidence($payment)) {
                return 'External checkout not verified closed';
            }
        }

        return null;
    }

    private function hasClosedCheckoutEvidence(Payment $payment): bool
    {
        if (! in_array($payment->state, [PaymentState::Cancelled, PaymentState::Failed], true) || $payment->verified_at === null) {
            return false;
        }

        $status = data_get($payment->response_payload, 'data.payment_status');
        if (in_array($status, ['cancelled', 'canceled', 'expired'], true)) {
            return true;
        }

        if ($payment->provider !== PaymentProvider::Thawani || $payment->provider_session_id === null
            || $payment->state !== PaymentState::Cancelled || ! in_array($payment->provider_payment_status, ['cancelled', 'canceled'], true)) {
            return false;
        }

        if (data_get($payment->response_payload, 'checkout_cancellation.session_id') === $payment->provider_session_id
            && data_get($payment->response_payload, 'checkout_cancellation.response.success') === true) {
            return true;
        }

        // Legacy cancel workflows verified unpaid and only marked a pending session
        // cancelled after cancelSession succeeded, but discarded the cancellation receipt.
        return $status === 'unpaid'
            && data_get($payment->response_payload, 'success') === true
            && data_get($payment->response_payload, 'data.session_id') === $payment->provider_session_id
            && $this->matchesCheckout($payment, $payment->response_payload ?? []);
    }

    private function canCloseCheckout(Payment $payment, string $reason): bool
    {
        return in_array($reason, ['Unresolved payment attempt; reconcile or cancel first', 'External checkout not verified closed'], true)
            && $payment->provider === PaymentProvider::Thawani
            && $payment->provider_session_id !== null && $payment->provider_session_id !== ''
            && $payment->provider_payment_id === null;
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function matchesCheckout(Payment $payment, array $response): bool
    {
        $reference = data_get($response, 'data.client_reference_id');
        $amount = data_get($response, 'data.total_amount');

        return data_get($response, 'data.session_id') === $payment->provider_session_id
            && ($reference === null || (string) $reference === $payment->reference)
            && ($amount === null || (is_numeric($amount) && (int) $amount === $payment->amount_baisa))
            && data_get($response, 'data.payment_id') === null
            && data_get($response, 'data.id') === null;
    }

    /**
     * @param  list<Payment>  $payments
     */
    private function closeUnpaidCheckouts(array $payments, PaymentGatewayManager $gateways): int
    {
        if ($payments === []) {
            $this->info('No unresolved checkout sessions. Run --dry-run before applying a purge.');

            return self::SUCCESS;
        }

        $gateway = $gateways->driver(PaymentProvider::Thawani->value);
        if (! $gateway instanceof PaymentGateway) {
            $this->error('Thawani gateway is unavailable. No records changed.');

            return self::FAILURE;
        }

        // Read every candidate before cancelling any. A paid, unknown or mismatched
        // response must be reconciled in the ordinary payment workflow instead.
        $verified = [];
        foreach ($payments as $payment) {
            try {
                $response = $gateway->retrieveSession((string) $payment->provider_session_id);
                $status = data_get($response, 'data.payment_status');
                if (data_get($response, 'success') !== true || ! $this->matchesCheckout($payment, $response)
                    || ! in_array($status, ['unpaid', 'cancelled', 'canceled', 'expired'], true)) {
                    $this->error("Payment {$payment->id}: gateway did not confirm an unpaid or closed session; reconcile first. No records changed.");

                    return self::FAILURE;
                }
                $verified[$payment->id] = $response;
            } catch (Throwable) {
                $this->error("Payment {$payment->id}: verification failed. No records changed.");

                return self::FAILURE;
            }
        }

        foreach ($payments as $payment) {
            $response = $verified[$payment->id];
            $status = data_get($response, 'data.payment_status');
            $payment->response_payload = $response;
            try {
                if ($status === 'unpaid') {
                    $receipt = $gateway->cancelSession((string) $payment->provider_session_id);
                    if (data_get($receipt, 'success') !== true) {
                        throw new \RuntimeException('Cancellation not confirmed.');
                    }
                    $response = $payment->checkoutCancellationPayload($receipt);
                    $status = 'cancelled';
                }
            } catch (Throwable) {
                // Earlier successful cancellations are retained; nothing is deleted.
                $this->error("Payment {$payment->id}: cancellation not confirmed. No records deleted. Earlier sessions may have been closed; retry after reconciliation.");

                return self::FAILURE;
            }
            $payment->forceFill([
                'state' => PaymentState::Cancelled,
                'provider_payment_status' => $status,
                'response_payload' => $response,
                'verified_at' => now(),
            ])->save();
            $this->info("Payment {$payment->id}: checkout verified closed.");
        }
        $this->info('Unpaid checkout sessions closed. No records deleted. Run --dry-run before applying a purge.');

        return self::SUCCESS;
    }

    private function accountingLinked(Model $record, string $type): bool
    {
        $types = array_unique([$type, $record->getMorphClass(), $record::class]);

        return DB::table('financial_events')->whereIn('subject_type', $types)->where('subject_id', $record->getKey())->exists()
            || DB::table('ledger_transactions')->whereIn('source_type', $types)->where('source_id', $record->getKey())->exists();
    }

    private function deleteDeliveryRecords(Model $record): void
    {
        DB::table('webhook_deliveries')->whereIn('webhookable_type', [$record->getMorphClass(), $record::class])->where('webhookable_id', $record->getKey())->delete();
    }
}
