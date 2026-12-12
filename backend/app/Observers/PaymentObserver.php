<?php

namespace App\Observers;

use App\Models\Payment;
use App\Services\CustomerNotificationService;

class PaymentObserver
{
    public function created(Payment $payment): void
    {
        $this->sendStatusNotification($payment);
    }

    public function updated(Payment $payment): void
    {
        if (
            !$payment->wasChanged('status')
            && !$payment->wasChanged('paid_at')
        ) {
            return;
        }

        $this->sendStatusNotification($payment);
    }

    private function sendStatusNotification(
        Payment $payment
    ): void {
        $booking = $payment->booking;

        if (!$booking) {
            return;
        }

        $user = $booking->user;

        if (!$user) {
            return;
        }

        // Không thông báo thanh toán thành công
        // khi chưa có thời gian xác nhận thanh toán.
        if (
            $payment->status === 'paid'
            && $payment->paid_at === null
        ) {
            return;
        }

        $amount = number_format(
            (float) $payment->amount,
            0,
            ',',
            '.'
        );

        $paidMessage = "Thanh toán {$amount}đ cho lịch hẹn #{$booking->id} đã được ghi nhận.";

        if ($booking->status === 'cancelled') {
            $paidMessage .= ' Lịch hẹn hiện đã bị hủy. Vui lòng liên hệ SalonBook để được hỗ trợ đối soát.';
        }

        $notification = match ($payment->status) {
            'paid' => [
                'type' => 'payment_paid',
                'title' => 'Thanh toán thành công',
                'message' => $paidMessage,
            ],

            'failed' => [
                'type' => 'payment_failed',
                'title' => 'Thanh toán thất bại',
                'message' => "Giao dịch thanh toán cho lịch hẹn #{$booking->id} không thành công.",
            ],

            'cancelled' => [
                'type' => 'payment_cancelled',
                'title' => 'Giao dịch đã bị hủy',
                'message' => "Giao dịch thanh toán của lịch hẹn #{$booking->id} đã bị hủy.",
            ],

            'expired' => [
                'type' => 'payment_expired',
                'title' => 'Giao dịch đã hết hạn',
                'message' => "Giao dịch thanh toán của lịch hẹn #{$booking->id} đã hết hạn.",
            ],

            default => null,
        };

        if ($notification === null) {
            return;
        }

        app(CustomerNotificationService::class)->send(
            $user,
            $notification['type'],
            $notification['title'],
            $notification['message'],
            "payment:{$payment->id}:{$payment->status}",
            [
                'booking_id' => $booking->id,
                'payment_id' => $payment->id,
            ]
        );
    }
}