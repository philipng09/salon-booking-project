<?php

namespace App\Http\Controllers;

use App\Models\Service;
use App\Models\ServiceView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ServiceViewController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $views = ServiceView::query()
            ->where('user_id', $request->user()->id)
            ->whereHas('service.salon')
            ->with(['service.salon'])
            ->orderByDesc('viewed_at')
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->filter(fn ($view) => $view->service && $view->service->salon)
            ->map(function ($view) {
                $service = $view->service;
                $salon = $service->salon;

                return [
                    'service_id' => $service->id,
                    'service_name' => $service->name,
                    'category' => $service->category,
                    'price' => $service->price,
                    'duration' => $service->duration,
                    'salon_id' => $salon->id,
                    'salon_name' => $salon->name,
                    'salon_address' => $salon->address,
                    'viewed_at' => $view->viewed_at?->toIso8601String(),
                ];
            })
            ->values();

        return response()->json([
            'data' => $views,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'service_id' => ['required', 'integer', 'min:1'],
        ]);

        $service = Service::query()
            ->whereHas('salon')
            ->findOrFail($data['service_id']);

        $now = now();

        DB::table('service_views')->upsert(
            [
                [
                    'user_id' => $request->user()->id,
                    'service_id' => $service->id,
                    'viewed_at' => $now->format('Y-m-d H:i:s.u'),
                    'created_at' => $now->format('Y-m-d H:i:s'),
                    'updated_at' => $now->format('Y-m-d H:i:s'),
                ],
            ],
            ['user_id', 'service_id'],
            ['viewed_at', 'updated_at']
        );

        return response()->json([
            'message' => 'Da ghi nhan dich vu vua xem.',
            'service_id' => $service->id,
        ]);
    }
}
