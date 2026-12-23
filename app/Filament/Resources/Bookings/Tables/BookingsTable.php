<?php

namespace App\Filament\Resources\Bookings\Tables;

use App\Modules\Events\Models\Booking;
use App\Modules\Events\Services\BookingApprovalService;
use App\Modules\Events\States\Booking\Cancelled;
use App\Modules\Events\States\Booking\PendingReview;
use App\Modules\Events\States\Booking\Rejected;
use App\Modules\Identity\Models\User;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;

class BookingsTable
{
    private static function canReviewRefund(): bool
    {
        $user = auth('web')->user();

        return $user instanceof User && ($user->isPanelAdministrator() || $user->checkPermissionTo('Update:PaymentRefund', 'web'));
    }

    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('reference')
                    ->label(__('admin.fields.reference'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('customer.name')
                    ->label(__('admin.fields.customer'))
                    ->searchable(),
                TextColumn::make('event.name')
                    ->label(__('admin.fields.event'))
                    ->searchable(),
                TextColumn::make('family_members_count')
                    ->label(__('admin.fields.family_members'))
                    ->counts('familyMembers'),
                TextColumn::make('state')
                    ->label(__('admin.fields.state'))
                    ->badge(),
                TextColumn::make('refund_review_required')
                    ->label(__('admin.fields.refund_review_required'))
                    ->formatStateUsing(fn (bool $state): string => $state ? __('admin.statuses.pending') : '-')
                    ->color('warning')->badge(),
                TextColumn::make('created_at')
                    ->label(__('admin.fields.created_at'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                TernaryFilter::make('refund_review_required')->label(__('admin.fields.refund_review_required')),
                SelectFilter::make('state')
                    ->label(__('admin.fields.state'))
                    ->options([
                        'pending_review' => __('admin.statuses.pending_review'),
                        'approved' => __('admin.statuses.approved'),
                        'rejected' => __('admin.statuses.rejected'),
                        'cancelled' => __('admin.statuses.cancelled'),
                    ]),
            ])
            ->recordActions([
                Action::make('approve')
                    ->label(__('admin.actions.approve'))
                    ->visible(fn (Booking $record): bool => $record->state instanceof PendingReview)
                    ->requiresConfirmation()
                    ->action(function (Booking $record, BookingApprovalService $approvalService): void {
                        $reviewer = auth('web')->user();

                        if (! $reviewer instanceof User) {
                            abort(403);
                        }

                        $approvalService->approve($record, $reviewer);
                    }),
                Action::make('reject')
                    ->label(__('admin.actions.reject'))
                    ->visible(fn (Booking $record): bool => $record->state instanceof PendingReview)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(function (Booking $record): void {
                        $record->forceFill([
                            'reviewed_by_user_id' => auth()->id(),
                            'reviewed_at' => now(),
                        ])->save();

                        $record->state->transitionTo(Rejected::class);
                    }),
                Action::make('cancel')
                    ->label(__('admin.actions.cancel'))
                    ->visible(fn (Booking $record): bool => ! $record->state instanceof Cancelled)
                    ->color('warning')
                    ->schema([
                        Textarea::make('reason')
                            ->label('سبب الإلغاء')
                            ->required()
                            ->maxLength(1000),
                    ])
                    ->requiresConfirmation()
                    ->action(function (Booking $record, array $data): void {
                        $record->forceFill([
                            'cancellation_reason' => trim((string) $data['reason']),
                        ])->save();
                        $record->state->transitionTo(Cancelled::class);
                    }),
                Action::make('completeRefundReview')
                    ->label(__('admin.actions.complete_refund_review'))
                    ->visible(fn (Booking $record): bool => $record->refund_review_required && self::canReviewRefund())
                    ->requiresConfirmation()
                    ->modalDescription(__('admin.fields.refund_review_completion_help'))
                    ->action(function (Booking $record): void {
                        abort_unless(self::canReviewRefund(), 403);
                        DB::transaction(function () use ($record): void {
                            $booking = Booking::query()->whereKey($record->id)->lockForUpdate()->firstOrFail();
                            if ($booking->refund_review_required) {
                                $booking->forceFill([
                                    'refund_review_required' => false,
                                    'refund_reviewed_at' => now(),
                                    'refund_reviewed_by_user_id' => auth('web')->id(),
                                ])->save();
                            }
                        });
                    }),
                ViewAction::make(),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
