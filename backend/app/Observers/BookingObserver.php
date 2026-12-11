<?php

namespace App\Observers;

use App\Models\Booking;
use App\Services\CustomerNotificationService;

class BookingObserver
{
    public function created(Booking $booking): void
    {
        $user = $booking->user;

        if (!$user) {
            return;
        }

        $salonName = $booking->salon?->name ?? 'SalonBook';

        app(CustomerNotificationService::class)->send(
            $user,
            'booking_created',
            'Đặt lịch thành công',
            "Lịch hẹn #{$booking->id} tại {$salonName} đã được tạo. Vui lòng theo dõi trạng thái lịch hẹn.",
            "booking:{$booking->id}:created",
            [
                'booking_id' => $booking->id,
            ]
        );
    }

    public function updated(Booking $booking): void
    {
        if (!$booking->wasChanged('status')) {
            return;
        }

        $user = $booking->user;

        if (!$user) {
            return;
        }

        $salonName = $booking->salon?->name ?? 'SalonBook';

        $notification = match ($booking->status) {
            'confirmed' => [
                'type' => 'booking_confirmed',
                'title' => 'Lịch hẹn đã được xác nhận',
                'message' => "Lịch hẹn #{$booking->id} tại {$salonName} đã được xác nhận.",
            ],

            'completed' => [
                'type' => 'booking_completed',
                'title' => 'Dịch vụ đã hoàn thành',
                'message' => "Lịch hẹn #{$booking->id} tại {$salonName} đã hoàn thành. Bạn có thể đánh giá dịch vụ.",
            ],

            'cancelled' => [
                'type' => 'booking_cancelled',
                'title' => 'Lịch hẹn đã được hủy',
                'message' => "Lịch hẹn #{$booking->id} tại {$salonName} đã được hủy. Vui lòng kiểm tra chi tiết lịch hẹn.",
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
            "booking:{$booking->id}:{$booking->status}",
            [
                'booking_id' => $booking->id,
            ]
        );
    }
}