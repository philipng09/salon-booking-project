<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class NotificationController extends Controller
{
    /**
     * GET /notifications
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'filter' => 'nullable|in:all,unread',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $user = $request->user();

        $query = $user->notifications()
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (($validated['filter'] ?? 'all') === 'unread') {
            $query->whereNull('read_at');
        }

        $notifications = $query->paginate(
            $validated['per_page'] ?? 20
        );

        $notifications->through(function ($notification) {
            $data = $notification->data;

            return [
                'id' => $notification->id,
                'type' => $data['type']
                    ?? $notification->type,
                'title' => $data['title'] ?? '',
                'message' => $data['message'] ?? '',
                'booking_id' => $data['booking_id'] ?? null,
                'payment_id' => $data['payment_id'] ?? null,
                'is_read' => $notification->read_at !== null,
                'read_at' => $notification->read_at,
                'created_at' => $notification->created_at,
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $notifications->items(),
            'unread_count' => $user
                ->unreadNotifications()
                ->count(),
            'pagination' => [
                'current_page' => $notifications->currentPage(),
                'last_page' => $notifications->lastPage(),
                'per_page' => $notifications->perPage(),
                'total' => $notifications->total(),
            ],
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * GET /notifications/unread-count
     */
    public function unreadCount(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'unread_count' => $request->user()
                ->unreadNotifications()
                ->count(),
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * PATCH /notifications/read-all
     */
    public function readAll(Request $request): JsonResponse
    {
        $user = $request->user();

        $user->unreadNotifications()->update([
            'read_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Đã đánh dấu tất cả thông báo là đã đọc.',
            'unread_count' => $user
                ->unreadNotifications()
                ->count(),
        ]);
    }

    /**
     * PATCH /notifications/{id}/read
     */
    public function markAsRead(
        Request $request,
        string $id
    ): JsonResponse {
        $user = $request->user();

        // Chỉ tìm thông báo thuộc tài khoản hiện tại.
        $notification = $user->notifications()
            ->whereKey($id)
            ->firstOrFail();

        if ($notification->read_at === null) {
            $notification->markAsRead();
        }

        return response()->json([
            'success' => true,
            'message' => 'Đã đánh dấu thông báo là đã đọc.',
            'unread_count' => $user
                ->unreadNotifications()
                ->count(),
        ]);
    }
}