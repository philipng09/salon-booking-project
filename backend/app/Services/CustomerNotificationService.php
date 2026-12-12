<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CustomerNotificationService
{
    /**
     * Tạo thông báo khách hàng.
     * event_key phải đại diện cho một sự kiện duy nhất.
     */
    public function send(
        User $user,
        string $type,
        string $title,
        string $message,
        string $eventKey,
        array $related = []
    ): bool {
        if ($user->role !== 'customer') {
            return false;
        }

        $data = array_merge($related, [
            'type' => $type,
            'title' => $title,
            'message' => $message,
        ]);

        $uniqueKey = hash(
            'sha256',
            $user->getMorphClass()
                . ':'
                . $user->getKey()
                . ':'
                . $eventKey
        );

        $inserted = DB::table('notifications')
            ->insertOrIgnore([
                'id' => (string) Str::uuid(),
                'type' => $type,
                'notifiable_type' => $user->getMorphClass(),
                'notifiable_id' => $user->getKey(),
                'event_key' => $uniqueKey,
                'data' => json_encode(
                    $data,
                    JSON_UNESCAPED_UNICODE
                        | JSON_THROW_ON_ERROR
                ),
                'read_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        return $inserted === 1;
    }
}