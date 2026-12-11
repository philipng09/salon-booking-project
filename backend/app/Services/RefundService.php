<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RefundService
{
    private const TIMEZONE = 'Asia/Ho_Chi_Minh';

    public function requestRefund(
        User $customer,
        int $bookingId,
        string $reason
    ): Refund {
        if ($customer->role !== 'customer') {
            throw new AuthorizationException(
                'Chi khach hang moi duoc gui yeu cau hoan tien.'
            );
        }

        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 1000) {
            throw ValidationException::withMessages([
                'reason' => 'Ly do hoan tien khong hop le.',
            ]);
        }

        return DB::transaction(function () use (
            $customer,
            $bookingId,
            $reason
        ) {
            // Lock Booking before Payment.
            $booking = Booking::where('user_id', $customer->id)
                ->lockForUpdate()
                ->findOrFail($bookingId);

            $payments = $booking->payments()
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $paidPayments = $payments->filter(
                fn ($payment) =>
                    $payment->status === 'paid'
                    || $payment->paid_at !== null
            );

            if ($paidPayments->count() !== 1) {
                throw ValidationException::withMessages([
                    'payment' =>
                        'Giao dich can duoc kiem tra thu cong.',
                ]);
            }

            $payment = $paidPayments->first();

            if (
                $payment->method !== 'vnpay'
                || $payment->status !== 'paid'
                || !$payment->paid_at
                || !filled($payment->order_code)
                || !filled($payment->transaction_ref)
                || !filled($payment->checkout_url)
                || (float) $payment->amount <= 0
            ) {
                throw ValidationException::withMessages([
                    'payment' =>
                        'Giao dich khong du dieu kien hoan tien.',
                ]);
            }

            // Return existing refund instead of creating duplicates.
            $existing = Refund::where(
                'payment_id',
                $payment->id
            )->lockForUpdate()->first();

            if ($existing) {
                return $existing;
            }

            if ($booking->status !== 'confirmed') {
                throw ValidationException::withMessages([
                    'booking' =>
                        'Trang thai lich hen khong cho phep hoan tien.',
                ]);
            }

            $bookingTime = Carbon::parse(
                $booking->booking_date->format('Y-m-d')
                    .' '.$booking->start_time,
                self::TIMEZONE
            );

            if (
                $bookingTime->lt(
                    now(self::TIMEZONE)->addHours(2)
                )
            ) {
                throw ValidationException::withMessages([
                    'booking' =>
                        'Chi duoc yeu cau hoan tien truoc gio hen toi thieu 2 gio.',
                ]);
            }

            $otherActive = $payments->contains(
                fn ($item) =>
                    $item->id !== $payment->id
                    && in_array(
                        $item->status,
                        ['pending', 'paid'],
                        true
                    )
            );

            if ($otherActive) {
                throw ValidationException::withMessages([
                    'payment' =>
                        'Lich hen con giao dich can doi soat.',
                ]);
            }

            return Refund::create([
                'payment_id' => $payment->id,
                'requested_by' => $customer->id,
                'amount' => $payment->amount,
                'reason' => $reason,
                'status' => Refund::STATUS_PENDING,
                'requested_at' => now(),
            ]);

        }, 3);
    }

    public function rejectRefund(
        User $admin,
        int $refundId,
        string $note
    ): Refund {
        if ($admin->role !== 'admin') {
            throw new AuthorizationException(
                'Chi Admin moi duoc xu ly hoan tien.'
            );
        }

        $note = trim($note);

        if ($note === '' || mb_strlen($note) > 1000) {
            throw ValidationException::withMessages([
                'note' => 'Ly do tu choi khong hop le.',
            ]);
        }

        return DB::transaction(function () use (
            $admin,
            $refundId,
            $note
        ) {
            $refund = Refund::lockForUpdate()
                ->findOrFail($refundId);

            if ($refund->status === Refund::STATUS_REJECTED) {
                return $refund;
            }

            if (!$refund->isPending()) {
                throw ValidationException::withMessages([
                    'refund' =>
                        'Yeu cau khong con o trang thai cho duyet.',
                ]);
            }

            $refund->update([
                'status' => Refund::STATUS_REJECTED,
                'admin_note' => $note,
            ]);

            return $refund->fresh();

        }, 3);
    }

    public function approveRefund(
        User $admin,
        int $refundId,
        ?string $note = null
    ): Refund {
        if (
            $admin->role !== 'admin'
            || $admin->status !== 'active'
        ) {
            throw new AuthorizationException(
                'Chi Admin dang hoat dong moi duoc duyet hoan tien.'
            );
        }

        // NG33: Approval remains disabled outside automated tests
        // until live Sandbox integration has been verified.
        if (
            !app()->environment('testing')
            && !\App\Services\RefundDemo::enabled()
        ) {
            throw ValidationException::withMessages([
                'refund' => 'Chuc nang duyet hoan tien dang kiem thu.',
            ]);
        }

        if (DB::transactionLevel() !== 0) {
            throw new \RuntimeException(
                'Refund approval requires an independent transaction.'
            );
        }

        $note = trim($note ?? '');

        if (mb_strlen($note) > 1000) {
            throw ValidationException::withMessages([
                'note' => 'Ghi chu khong hop le.',
            ]);
        }

        $gateway = app(VnpayRefundService::class);

        $snapshot = Refund::findOrFail($refundId);
        $originalPayment = Payment::findOrFail(
            $snapshot->payment_id
        );

        $prepared = DB::transaction(function () use (
            $admin,
            $refundId,
            $note,
            $gateway,
            $originalPayment
        ) {
            $booking = Booking::lockForUpdate()
                ->findOrFail($originalPayment->booking_id);

            $payments = $booking->payments()
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $payment = $payments->firstWhere(
                'id',
                $originalPayment->id
            );

            $refund = Refund::lockForUpdate()
                ->findOrFail($refundId);

            if (
                !$payment
                || (int) $refund->payment_id !== (int) $payment->id
                || (int) $refund->requested_by !== (int) $booking->user_id
            ) {
                throw ValidationException::withMessages([
                    'refund' => 'Ho so hoan tien khong khop.',
                ]);
            }

            // Repeated approval must never submit a second refund.
            if (!$refund->isPending()) {
                return null;
            }

            if ($booking->status !== 'confirmed') {
                throw ValidationException::withMessages([
                    'booking' => 'Lich hen khong con hop le.',
                ]);
            }

            $bookingTime = Carbon::parse(
                $booking->booking_date->format('Y-m-d')
                    .' '.$booking->start_time,
                self::TIMEZONE
            );

            $requestedAt = $refund->requested_at;

            if (
                !$requestedAt
                || $requestedAt->gt(
                    $bookingTime->copy()->subHours(2)
                )
                || $bookingTime->lte(now(self::TIMEZONE))
            ) {
                throw ValidationException::withMessages([
                    'booking' => 'Lich hen da qua thoi gian xu ly.',
                ]);
            }

            if (
                $payment->method !== 'vnpay'
                || $payment->status !== 'paid'
                || !$payment->paid_at
                || (string) $payment->amount !== (string) $refund->amount
            ) {
                throw ValidationException::withMessages([
                    'payment' => 'Giao dich khong du dieu kien.',
                ]);
            }

            $otherActive = $payments->contains(
                fn ($item) =>
                    $item->id !== $payment->id
                    && (
                        $item->paid_at !== null
                        || in_array(
                            $item->status,
                            ['pending', 'paid'],
                            true
                        )
                    )
            );

            if ($otherActive) {
                throw ValidationException::withMessages([
                    'payment' => 'Con giao dich can doi soat.',
                ]);
            }

            $requestId = bin2hex(random_bytes(16));

            // Validate the original payment before cancelling booking.
            // This method builds a request but does not send HTTP.
            $gateway->buildRefundRequest(
                $payment,
                $requestId,
                $admin->id
            );

            $refund->update([
                'status' => Refund::STATUS_PROCESSING,
                'approved_by' => $admin->id,
                'approved_at' => now(),
                'submitted_at' => now(),
                'request_id' => $requestId,
                'admin_note' => $note ?: null,
            ]);

            if ($booking->voucher_id !== null) {
                $voucher = \App\Models\Voucher::lockForUpdate()
                    ->find($booking->voucher_id);

                if ($voucher && $voucher->used_count > 0) {
                    $voucher->decrement('used_count');
                }
            }

            $booking->update([
                'status' => 'cancelled',
                'expires_at' => null,
            ]);

            return [
                'payment' => $payment,
                'request_id' => $requestId,
            ];
        }, 3);

        if ($prepared === null) {
            return Refund::findOrFail($refundId);
        }

        // HTTP must run outside database transactions.
        // Never retry automatically after an uncertain response.
        try {
            $result = $gateway->submit(
                $prepared['payment'],
                $prepared['request_id'],
                $admin->id
            );
        } catch (\Throwable $e) {
            $result = [
                'status' => 'unknown',
                'verified' => false,
            ];
        }

        return DB::transaction(function () use (
            $refundId,
            $prepared,
            $result
        ) {
            $refund = Refund::lockForUpdate()
                ->findOrFail($refundId);

            if (
                $refund->status !== Refund::STATUS_PROCESSING
                || $refund->request_id !== $prepared['request_id']
            ) {
                return $refund;
            }

            $verified = ($result['verified'] ?? false) === true;

            $status = $verified
                ? ($result['status'] ?? 'unknown')
                : 'unknown';

            if (!in_array($status, [
                'succeeded',
                'processing',
                'failed',
                'unknown',
            ], true)) {
                $status = 'unknown';
            }

            $refund->update([
                'status' => $status,
                'response_code' => $result['response_code'] ?? null,
                'gateway_status' => $verified
                    ? ($result['gateway_status'] ?? null)
                    : null,
                'transaction_ref' => $verified
                    ? ($result['transaction_ref'] ?? null)
                    : null,
                'refunded_at' => $status === 'succeeded'
                    ? now()
                    : null,
            ]);

            return $refund->fresh();
        }, 3);
    }
}