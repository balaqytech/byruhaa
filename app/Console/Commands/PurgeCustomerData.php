<?php

namespace App\Console\Commands;

use App\Enums\PaymentState;
use App\Modules\Events\Models\Booking;
use App\Modules\Events\Models\EventInterest;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\Wallet;
use App\Modules\Finance\Models\WalletTopUp;
use App\Modules\Identity\Models\Customer;
use App\Modules\Identity\Models\MinorProfile;
use App\Modules\Store\Models\Order;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class PurgeCustomerData extends Command
{
    protected $signature = 'customers:purge {customer : Customer ID} {--dry-run : Preview the cleanup} {--apply : Apply the entire cleanup after reviewing the preview}';

    protected $description = 'Purge an entire customer account only when no confirmed or unresolved financial activity exists';

    public function handle(): int
    {
        $id = filter_var($this->argument('customer'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || ($this->option('dry-run') && $this->option('apply'))) {
            $this->error('Provide a positive customer ID and use either --dry-run or --apply.');

            return self::INVALID;
        }

        $apply = (bool) $this->option('apply');
        if ($apply && app()->isProduction() && ! app()->isDownForMaintenance()) {
            $this->error('Put the application in maintenance mode and stop payment and webhook workers before applying a purge.');

            return self::FAILURE;
        }

        $files = [];
        $result = DB::transaction(function () use ($id, $apply, &$files): int {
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
            $payments = Payment::query()->where(function ($query) use ($installmentIds, $orders, $topUps) {
                $query->whereIn('booking_installment_id', $installmentIds)
                    ->orWhere(fn ($query) => $query->where('subject_type', 'store_order')->whereIn('subject_reference', $orders->pluck('reference')))
                    ->orWhere(fn ($query) => $query->where('subject_type', 'wallet_topup')->whereIn('subject_reference', $topUps->pluck('reference')))
                    ->orWhereIn('id', $topUps->pluck('payment_id')->filter());
            })->lockForUpdate()->get();

            $blockers = [];
            $topUpReferences = $topUps->pluck('reference');
            $orderReferences = $orders->pluck('reference');
            foreach ($payments as $payment) {
                if (($payment->subject_type === 'wallet_topup' && ! $topUpReferences->contains($payment->subject_reference))
                    || ($payment->subject_type === 'store_order' && ! $orderReferences->contains($payment->subject_reference))
                    || ($payment->subject_type !== null && ! in_array($payment->subject_type, ['wallet_topup', 'store_order'], true))) {
                    $blockers[] = ['Payment', $payment->id, 'Payment linked to an unrelated subject'];
                }
                if ($payment->booking_installment_id !== null && ! $installmentIds->contains($payment->booking_installment_id)) {
                    $blockers[] = ['Payment', $payment->id, 'Payment shared with another booking'];
                }
                if ($reason = $this->paymentBlocker($payment)) {
                    $blockers[] = ['Payment', $payment->id, $reason];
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
                ['Store orders', $orders->count()], ['Unconfirmed payments', $payments->count()], ['Wallets', $wallets->count()],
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
            foreach ([$customer, ...$bookings, ...$orders, ...$payments, ...$minors, ...$wallets, ...$topUps, ...$interests] as $record) {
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
        }, 3);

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
        if (DB::table('thawani_webhook_events')->where('payment_id', $payment->id)->whereIn('status', ['received', 'failed', 'rejected'])->exists()) {
            return 'Unresolved payment callback; reconcile first';
        }
        if ($payment->provider_payment_id !== null
            || $payment->provider_payment_status !== null && ! in_array($payment->provider_payment_status, ['cancelled', 'canceled', 'expired'], true)) {
            return 'Unresolved payment attempt; reconcile or cancel first';
        }
        if ($payment->provider_session_id !== null || $payment->request_payload !== null || $payment->checkout_url !== null || $payment->provider_invoice !== null) {
            $verifiedStatus = data_get($payment->response_payload, 'data.payment_status');
            if ($payment->state === PaymentState::Pending || $payment->verified_at === null || ! in_array($verifiedStatus, ['cancelled', 'canceled', 'expired'], true)) {
                return 'External checkout not verified closed';
            }
        }

        return null;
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
