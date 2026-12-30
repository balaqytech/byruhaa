<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PaymentRefundState;
use App\Http\Controllers\Controller;
use App\Modules\Events\Models\Booking;
use App\Modules\Events\Models\BookingFamilyMember;
use App\Modules\Events\Services\AdminIntegrationBookingCancellation;
use App\Modules\Events\Services\AdminIntegrationBookingReview;
use App\Modules\Events\Services\BookingPaymentSummary;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\PaymentRefund;
use App\Modules\Identity\Models\Customer;
use App\Modules\Identity\Models\FamilyMember;
use App\Modules\Identity\Models\User;
use App\Modules\Store\Models\Order;
use App\Modules\Store\Models\OrderRefundRequest;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class AdminIntegrationController extends Controller
{
    public function approve(Request $request, string $reference, AdminIntegrationBookingReview $review): JsonResponse
    {
        return $this->review($request, $reference, $review, null);
    }

    public function reject(Request $request, string $reference, AdminIntegrationBookingReview $review): JsonResponse
    {
        $this->staff($request, 'Update:Booking');
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $reason = trim($data['reason']);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'A rejection reason is required.']);
        }

        return $this->review($request, $reference, $review, $reason);
    }

    public function cancel(Request $request, string $reference, AdminIntegrationBookingCancellation $cancellation): JsonResponse
    {
        abort_unless(config('byruhaa.admin_integration.cancel_enabled'), 403, 'Booking cancellation via the integration is disabled.');
        $staff = $this->staff($request, 'Cancel:Booking');
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $reason = trim($data['reason']);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'A cancellation reason is required.']);
        }

        $outcome = 'error';
        try {
            $result = $cancellation->cancel($staff, $reference, $reason);
            $outcome = $result['status'];

            return response()->json(['data' => $result]);
        } catch (HttpExceptionInterface $exception) {
            $outcome = (string) $exception->getStatusCode();
            throw $exception;
        } finally {
            Log::info('admin_integration.booking_cancellation', [
                'staff_id' => $staff->id,
                'reference' => $reference,
                'outcome' => $outcome,
            ]);
        }
    }

    public function bookings(Request $request, BookingPaymentSummary $paymentSummary): JsonResponse
    {
        $this->staff($request, 'ViewAny:Booking');
        $data = $request->validate([
            ...$this->paginationRules(),
            ...$this->dateRules(),
            'reference' => ['sometimes', 'string', 'max:120'],
            'event_id' => ['sometimes', 'integer', 'min:1'],
            'state' => ['sometimes', Rule::in(['pending_review', 'approved', 'rejected', 'cancelled'])],
        ]);
        $query = Booking::query()->select([
            'id', 'event_id', 'customer_id', 'reference', 'state', 'created_at', 'updated_at',
            'reviewed_at', 'reviewed_by_user_id', 'total_baisa', 'currency', 'refund_review_required', 'contract_required',
        ])->with([
            'event:id,name,requires_contract', 'customer:id,name', 'reviewer:id,name',
            'familyMembers:id,booking_id,family_member_id', 'familyMembers.familyMember:id,name,birth_date,grade', 'familyMembers.contract',
        ])
            ->when(isset($data['reference']), fn ($query) => $query->where('reference', $data['reference']))
            ->when(isset($data['event_id']), fn ($query) => $query->where('event_id', $data['event_id']))
            ->when(isset($data['state']), fn ($query) => $query->where('state', $data['state']));
        $this->constrainDates($query, $data, 'created_at');

        $page = $query->orderByDesc('id')->paginate($request->integer('per_page', 20), page: $request->integer('page', 1));
        $paymentSummary->load(new Collection($page->items()));
        $page->through(function (Booking $booking) use ($paymentSummary): array {
            $bookedOn = $booking->created_at?->copy()->setTimezone('Asia/Muscat')->startOfDay();

            return [
                'reference' => $booking->reference,
                'event_id' => $booking->event_id,
                'event_title' => $booking->event?->name,
                'customer_id' => $booking->customer_id,
                'customer_name' => $booking->customer?->name,
                'participants' => $booking->familyMembers->map(function (BookingFamilyMember $participant) use ($bookedOn): array {
                    $member = $participant->familyMember;

                    return [
                        'name' => $member?->name,
                        'age' => $member === null || $bookedOn === null ? null : $member->ageAt($bookedOn->copy()->shiftTimezone($member->birth_date->timezone)),
                        'grade' => $member?->grade,
                    ];
                })->values()->all(),
                'state' => (string) $booking->state->getValue(),
                'contract_status' => $booking->contractStatus(),
                ...$paymentSummary->forBooking($booking),
                'refund_review_required' => $booking->refund_review_required,
                'created_at' => $booking->created_at?->toIso8601String(),
                'updated_at' => $booking->updated_at?->toIso8601String(),
                'reviewed_at' => $booking->reviewed_at?->toIso8601String(),
                'reviewer_name' => $booking->reviewed_at === null ? null : $booking->reviewer?->name,
            ];
        });

        return response()->json($page);
    }

    public function payments(Request $request): JsonResponse
    {
        $this->staff($request, 'ViewAny:Payment');
        $data = $request->validate([...$this->paginationRules(), ...$this->dateRules(required: true)]);
        $query = Payment::query()->select([
            'id', 'reference', 'subject_type', 'subject_reference', 'state', 'paid_at', 'amount_baisa', 'currency', 'booking_installment_id',
        ])->with([
            'bookingInstallment:id,booking_payment_schedule_id',
            'bookingInstallment.paymentSchedule:id,booking_id',
            'bookingInstallment.paymentSchedule.booking:id,reference',
        ]);
        $this->constrainDates($query, $data, 'paid_at');

        $page = $query->orderByDesc('paid_at')->orderByDesc('id')
            ->paginate($request->integer('per_page', 20), page: $request->integer('page', 1));

        $page->through(function (Payment $payment): array {
            $bookingReference = $payment->bookingInstallment?->paymentSchedule?->booking?->reference;

            return [
                'id' => $payment->id,
                'reference' => $payment->reference,
                'subject_type' => $bookingReference === null ? $payment->subject_type : 'booking',
                'subject_reference' => $bookingReference ?? $payment->subject_reference,
                'state' => $payment->state->value,
                'paid_at' => $payment->paid_at?->toJSON(),
                'amount_baisa' => $payment->amount_baisa,
                'currency' => $payment->currency,
            ];
        });

        return response()->json($page);
    }

    public function refunds(Request $request): JsonResponse
    {
        $this->staff($request, 'ViewAny:PaymentRefund');
        $data = $request->validate([...$this->paginationRules(), ...$this->dateRules(required: true)]);
        $query = PaymentRefund::query()->select(['id', 'reference', 'payment_id', 'state', 'processed_at', 'amount_baisa', 'currency'])
            ->where('state', PaymentRefundState::Succeeded->value);
        $this->constrainDates($query, $data, 'processed_at');

        return response()->json($query->orderByDesc('processed_at')->orderByDesc('id')
            ->paginate($request->integer('per_page', 20), page: $request->integer('page', 1)));
    }

    public function orders(Request $request): JsonResponse
    {
        $this->staff($request, 'ViewAny:Order');
        $data = $request->validate([...$this->paginationRules(), ...$this->dateRules()]);
        $query = Order::query()->select(['id', 'reference', 'status', 'created_at', 'paid_at', 'total_baisa', 'currency']);
        $this->constrainDates($query, $data, 'created_at');
        $page = $query->orderByDesc('id')->paginate($request->integer('per_page', 20), page: $request->integer('page', 1));
        $orders = array_map(static function (Order $order): array {
            $paidAt = $order->getAttribute('paid_at');

            return [
                'reference' => $order->reference,
                'status' => (string) $order->status->getValue(),
                'created_at' => $order->created_at?->toIso8601String(),
                'paid_at' => $paidAt instanceof DateTimeInterface ? $paidAt->format(DATE_ATOM) : null,
                'total_baisa' => $order->total_baisa,
                'currency' => $order->currency,
            ];
        }, $page->items());

        return response()->json([...$page->toArray(), 'data' => $orders]);
    }

    public function storeRefunds(Request $request): JsonResponse
    {
        $this->staff($request, 'ViewAny:OrderRefundRequest');
        $data = $request->validate([...$this->paginationRules(), ...$this->dateRules(required: true)]);
        $query = OrderRefundRequest::query()->select(['id', 'reference', 'order_id', 'payment_refund_id', 'status', 'paid_at', 'amount_baisa', 'currency'])
            ->where('status', 'paid');
        $this->constrainDates($query, $data, 'paid_at');

        return response()->json($query->orderByDesc('paid_at')->orderByDesc('id')
            ->paginate($request->integer('per_page', 20), page: $request->integer('page', 1)));
    }

    public function customers(Request $request): JsonResponse
    {
        $this->staff($request, 'ViewAny:Customer');
        $data = $request->validate([
            ...$this->paginationRules(),
            ...$this->dateRules(),
            'search' => ['sometimes', 'required', 'string', 'min:2', 'max:100'],
        ]);
        $query = Customer::query()->select(['id', 'name', 'created_at']);
        $this->constrainDates($query, $data, 'created_at');

        if (isset($data['search'])) {
            $pattern = strtr((string) $data['search'], ['!' => '!!', '%' => '!%', '_' => '!_']);
            $query->whereRaw("name LIKE ? ESCAPE '!'", ['%'.$pattern.'%']);
        }

        return response()->json($query->orderByDesc('id')
            ->paginate($request->integer('per_page', 20), page: $request->integer('page', 1))
            ->appends($data));
    }

    public function customer(Request $request, string $id): JsonResponse
    {
        $staff = $this->staff($request, 'View:Customer');
        $customerId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($customerId === false, 404);

        $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'family_members_page' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'bookings_page' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'orders_page' => ['sometimes', 'integer', 'min:1', 'max:1000'],
        ]);

        $customer = Customer::query()->select(['id', 'name', 'created_at'])->findOrFail($customerId);
        $perPage = $request->integer('per_page', 20);
        $family = $customer->familyMembers()->select(['id', 'name', 'grade'])->orderBy('id')
            ->paginate($perPage, pageName: 'family_members_page')
            ->through(fn (FamilyMember $member): array => [
                'id' => $member->id,
                'name' => $member->name,
                'grade' => $member->grade,
            ]);

        $data = [
            'id' => $customer->id,
            'name' => $customer->name,
            'created_at' => $customer->created_at?->toIso8601String(),
            'family_members' => $this->pageSummary($family),
        ];

        if ($staff->checkPermissionTo('ViewAny:Booking', 'web')) {
            $bookings = $customer->bookings()->select(['id', 'reference', 'event_id', 'state', 'created_at'])
                ->with('event:id,name')->orderByDesc('id')->paginate($perPage, pageName: 'bookings_page')
                ->through(fn (Booking $booking): array => [
                    'reference' => $booking->reference,
                    'event_id' => $booking->event_id,
                    'event_title' => $booking->event?->name,
                    'state' => (string) $booking->state->getValue(),
                    'created_at' => $booking->created_at?->toIso8601String(),
                ]);
            $data['bookings'] = $this->pageSummary($bookings);
        }

        if ($staff->checkPermissionTo('ViewAny:Order', 'web')) {
            $orders = Order::query()->select(['id', 'reference', 'status', 'created_at', 'total_baisa', 'currency'])
                ->where('customer_id', $customer->id)->orderByDesc('id')->paginate($perPage, pageName: 'orders_page')
                ->through(fn (Order $order): array => [
                    'reference' => $order->reference,
                    'status' => (string) $order->status->getValue(),
                    'created_at' => $order->created_at?->toIso8601String(),
                    'total_baisa' => $order->total_baisa,
                    'currency' => $order->currency,
                ]);
            $data['orders'] = $this->pageSummary($orders);
        }

        return response()->json(['data' => $data]);
    }

    /**
     * @template TItem of array<string, mixed>
     *
     * @param  LengthAwarePaginator<covariant int, covariant TItem>  $page
     * @return array{data: list<TItem>, current_page: int, last_page: int, per_page: int, total: int}
     */
    private function pageSummary(LengthAwarePaginator $page): array
    {
        return [
            'data' => array_values($page->items()),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ];
    }

    private function review(Request $request, string $reference, AdminIntegrationBookingReview $review, ?string $reason): JsonResponse
    {
        abort_unless(config('byruhaa.admin_integration.review_enabled'), 403, 'Booking review via the integration is disabled.');
        $staff = $this->staff($request, $reason === null ? 'Approve:Booking' : 'Update:Booking');
        $outcome = 'error';
        try {
            $result = $review->review($staff, $reference, $reason);
            $outcome = $result['status'];

            return response()->json(['data' => $result]);
        } catch (HttpExceptionInterface $exception) {
            $outcome = (string) $exception->getStatusCode();

            throw $exception;
        } finally {
            Log::info('admin_integration.booking_review', [
                'staff_id' => $staff->id,
                'reference' => $reference,
                'operation' => $reason === null ? 'approve' : 'reject',
                'outcome' => $outcome,
            ]);
        }
    }

    private function staff(Request $request, string $permission): User
    {
        $user = $request->attributes->get('adminIntegrationStaff');
        abort_unless($user instanceof User && $user->checkPermissionTo($permission, 'web'), 403, 'Staff permission required.');

        return $user;
    }

    /** @return array<string, list<string>> */
    private function paginationRules(): array
    {
        return ['page' => ['sometimes', 'integer', 'min:1', 'max:1000'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:50']];
    }

    /** @return array<string, list<string>> */
    private function dateRules(bool $required = false): array
    {
        return [
            'from' => [$required ? 'required' : 'required_with:to', 'date_format:Y-m-d'],
            'to' => [$required ? 'required' : 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  array<string, mixed>  $data
     */
    private function constrainDates(Builder $query, array $data, string $column): void
    {
        if (! isset($data['from'], $data['to'])) {
            return;
        }

        $start = CarbonImmutable::parse((string) $data['from'], 'Asia/Muscat')->startOfDay();
        $end = CarbonImmutable::parse((string) $data['to'], 'Asia/Muscat')->startOfDay()->addDay();
        if ($start->diffInDays($end) > 93) {
            throw ValidationException::withMessages(['to' => 'Choose a period of up to 93 days.']);
        }

        $query->where($column, '>=', $start->utc())->where($column, '<', $end->utc());
    }
}
