<?php

namespace App\Console\Commands;

use App\Modules\Events\Models\Booking;
use App\Modules\Identity\Models\Customer;
use App\Modules\Store\Models\Order;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PurgeCustomerData extends Command
{
    protected $signature = 'customers:purge {customer : Customer ID} {--dry-run : Preview the cleanup} {--apply : Apply the cleanup after reviewing the preview}';

    protected $description = 'Purge customer records that have no payment, accounting, or fulfillment dependencies';

    public function handle(): int
    {
        $id = filter_var($this->argument('customer'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || ($this->option('dry-run') && $this->option('apply'))) {
            $this->error('Provide a positive customer ID and use either --dry-run or --apply.');

            return self::INVALID;
        }

        $apply = (bool) $this->option('apply');

        return DB::transaction(function () use ($id, $apply): int {
            $customer = Customer::query()->lockForUpdate()->find($id);
            if ($customer === null) {
                $this->error('Customer not found.');

                return self::FAILURE;
            }

            $familyIds = DB::table('family_members')->where('customer_id', $id)->lockForUpdate()->pluck('id');
            $rows = [];
            $retained = DB::table('minor_profiles')->whereIn('family_member_id', $familyIds)->exists()
                || DB::table('wallet_withdrawal_requests')->where('guardian_customer_id', $id)->exists()
                || DB::table('store_order_refund_requests')->where('customer_id', $id)->exists()
                || $this->accountingLinked($customer, 'customer');

            foreach (Booking::query()->where('customer_id', $id)->lockForUpdate()->get() as $booking) {
                $reason = $this->bookingBlocker($booking);
                $rows[] = ['Booking', $booking->id, $reason ?? 'Purge'];
                $retained = $retained || $reason !== null;
                if ($apply && $reason === null) {
                    $booking->delete();
                }
            }

            $minorIds = DB::table('minor_profiles')->whereIn('family_member_id', $familyIds)->pluck('id');
            foreach (Order::query()->where(fn ($query) => $query->where('customer_id', $id)->orWhereIn('minor_profile_id', $minorIds))->lockForUpdate()->get() as $order) {
                $reason = $this->orderBlocker($order);
                $rows[] = ['Store order', $order->id, $reason ?? 'Purge'];
                $retained = $retained || $reason !== null;
                if ($apply && $reason === null) {
                    $order->delete();
                }
            }

            // On a dry run, exclude the booking participants that the plan would delete.
            $purgedBookingIds = array_column(array_filter($rows, fn (array $row): bool => $row[0] === 'Booking' && $row[2] === 'Purge'), 1);
            $retained = $retained || DB::table('booking_family_members')->whereIn('family_member_id', $familyIds)
                ->whereNotIn('booking_id', $purgedBookingIds)->exists();

            foreach ([
                'store_carts' => 'customer_id',
                'customer_phone_verifications' => 'customer_id',
                'event_interests' => 'customer_id',
            ] as $table => $column) {
                $query = DB::table($table)->where($column, $id);
                $rows[] = [$table, $query->count(), 'Purge'];
                if ($apply) {
                    $query->delete();
                }
            }

            $rows[] = ['Customer and remaining dependents', $id, $retained ? 'Preserve: protected records or minor-account lifecycle' : 'Purge'];
            if ($apply && ! $retained) {
                $customer->delete();
            }

            $this->table(['Record', 'ID / count', 'Decision'], $rows);
            $this->info($apply ? 'Cleanup applied.' : 'Dry run. No records changed.');

            return self::SUCCESS;
        });
    }

    private function bookingBlocker(Booking $booking): ?string
    {
        if (! in_array($booking->state->getValue(), ['pending_review', 'rejected', 'cancelled'], true)) {
            return 'Preserve: booking state';
        }

        $id = $booking->id;
        $participants = DB::table('booking_family_members')->where('booking_id', $id)->select('id');

        if (DB::table('booking_payment_schedules')->where('booking_id', $id)->exists()
            || DB::table('booking_seat_allocations')->where('booking_id', $id)->exists()
            || DB::table('event_contracts')->whereIn('booking_family_member_id', $participants)->exists()
            || DB::table('affiliate_referrals')->where('booking_id', $id)->exists()
            || DB::table('affiliate_commissions')->where('booking_id', $id)->exists()
            || DB::table('coupon_redemptions')->where('booking_id', $id)->exists()
            || $this->accountingLinked($booking, 'booking')) {
            return 'Preserve: payment, contract, allocation, or accounting history';
        }

        return null;
    }

    private function orderBlocker(Order $order): ?string
    {
        if ($order->paid_at !== null || $order->payment_reference !== null
            || ! in_array($order->status->getValue(), ['cancelled', 'expired'], true)) {
            return 'Preserve: payment or fulfillment state';
        }

        if (DB::table('payments')->where('subject_type', 'store_order')->where('subject_reference', $order->reference)->exists()
            || DB::table('store_order_inventory_reservations')->where('order_id', $order->id)->exists()
            || DB::table('store_order_refund_requests')->where('order_id', $order->id)->exists()
            || DB::table('wallet_movements')->where('order_reference', $order->reference)->exists()
            || DB::table('wallet_purchase_allocations')->where('order_reference', $order->reference)->exists()
            || DB::table('wallet_settlements')->where('order_reference', $order->reference)->exists()
            || $this->accountingLinked($order, 'store_order')) {
            return 'Preserve: payment, inventory, wallet, refund, or accounting history';
        }

        return null;
    }

    private function accountingLinked(Booking|Customer|Order $record, string $type): bool
    {
        $types = array_unique([$type, $record->getMorphClass(), $record::class]);

        return DB::table('financial_events')->whereIn('subject_type', $types)->where('subject_id', $record->id)->exists()
            || DB::table('ledger_transactions')->whereIn('source_type', $types)->where('source_id', $record->id)->exists();
    }
}
