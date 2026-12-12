<?php

namespace App\Console\Commands;

use App\Models\Booking;
use App\Services\CustomerNotificationService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SendBookingReminders extends Command
{
    protected $signature = 'notifications:booking-reminders';

    protected $description =
        'Gửi thông báo nhắc lịch hẹn trong vòng 24 giờ';

    public function handle(
        CustomerNotificationService $notificationService
    ): int {
        $timezone = 'Asia/Ho_Chi_Minh';

        $now = Carbon::now($timezone);
        $until = $now->copy()->addHours(24);

        $sent = 0;

        Booking::query()
            ->where('status', 'confirmed')
            ->whereBetween('booking_date', [
                $now->toDateString(),
                $until->toDateString(),
            ])
            ->chunkById(100, function ($bookings) use (
                $now,
                $until,
                $timezone,
                $notificationService,
                &$sent
            ) {
                foreach ($bookings as $item) {

                    DB::transaction(function () use (
                        $item,
                        $now,
                        $until,
                        $timezone,
                        $notificationService,
                        &$sent
                    ) {
                        $booking = Booking::query()
                            ->lockForUpdate()
                            ->find($item->id);

                        if (
                            !$booking
                            || $booking->status !== 'confirmed'
                            || !$booking->user
                        ) {
                            return;
                        }

                        $date = $booking->booking_date
                            ->format('Y-m-d');

                        $time = substr(
                            (string) $booking->start_time,
                            0,
                            5
                        );

                        $appointment = Carbon::createFromFormat(
                            'Y-m-d H:i',
                            "{$date} {$time}",
                            $timezone
                        );

                        if (
                            $appointment->lte($now)
                            || $appointment->gt($until)
                        ) {
                            return;
                        }

                        $salonName = $booking->salon?->name
                            ?? 'SalonBook';

                        $formattedDate = $appointment
                            ->format('H:i d/m/Y');

                        $created = $notificationService->send(
                            $booking->user,
                            'booking_reminder',
                            'Nhắc lịch hẹn',
                            "Bạn có lịch hẹn tại {$salonName} lúc {$formattedDate}. Vui lòng đến đúng giờ.",
                            "booking:{$booking->id}:reminder:{$date}:{$time}",
                            [
                                'booking_id' => $booking->id,
                            ]
                        );

                        if ($created) {
                            $sent++;
                        }
                    });
                }
            });

        $this->info(
            "Đã gửi {$sent} thông báo nhắc lịch hẹn."
        );

        return self::SUCCESS;
    }
}