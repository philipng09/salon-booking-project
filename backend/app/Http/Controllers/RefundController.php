<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\Refund;
use App\Services\RefundService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class RefundController extends Controller
{
    public function __construct(
        private RefundService $service
    ) {
    }

    private function serialize(
        Refund $refund,
        bool $admin = false
    ): array {
        $data = [
            'id' => $refund->id,
            'booking_id' => $refund->payment->booking_id,
            'payment_id' => $refund->payment_id,
            'amount' => $refund->amount,
            'reason' => $refund->reason,
            'status' => $refund->status,
            'requested_at' => $refund->requested_at,
            'approved_at' => $refund->approved_at,
            'refunded_at' => $refund->refunded_at,
        ];

        if ($admin) {
            $data = array_merge($data, [
                'requested_by' => $refund->requested_by,
                'approved_by' => $refund->approved_by,
                'request_id' => $refund->request_id,
                'transaction_ref' => $refund->transaction_ref,
                'response_code' => $refund->response_code,
                'gateway_status' => $refund->gateway_status,
                'admin_note' => $refund->admin_note,
                'submitted_at' => $refund->submitted_at,
                'booking_status' =>
                    $refund->payment->booking->status,
                'payment_status' =>
                    $refund->payment->status,
            ]);
        }

        return $data;
    }

    // Customer: view refund for an owned booking.
    public function showCustomer(
        Request $request,
        int $id
    ): JsonResponse {
        $booking = Booking::where(
            'user_id',
            $request->user()->id
        )->findOrFail($id);

        $refunds = Refund::with('payment')
            ->whereIn(
                'payment_id',
                $booking->payments()->pluck('id')
            )
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'booking_id' => $booking->id,
            'demo_mode' => \App\Services\RefundDemo::enabled(),
            'refunds' => $refunds->map(
                fn (Refund $refund) =>
                    $this->serialize($refund)
            ),
        ])->header('Cache-Control', 'no-store');
    }

    // Customer: request full refund.
    public function store(
        Request $request,
        int $id
    ): JsonResponse {
        // Do not accept live requests while approval is disabled.
        if (
            !app()->environment('testing')
            && !\App\Services\RefundDemo::enabled()
        ) {
            throw ValidationException::withMessages([
                'refund' =>
                    'Refund requests are temporarily unavailable.',
            ]);
        }

        $data = $request->validate([
            'reason' => 'required|string|max:1000',
        ]);

        $refund = $this->service->requestRefund(
            $request->user(),
            $id,
            $data['reason']
        );

        return response()->json([
            'message' => 'Refund request received.',
            'refund' => $this->serialize(
                $refund->load('payment')
            ),
        ], $refund->wasRecentlyCreated ? 201 : 200);
    }

    // Admin: list refund requests.
    public function indexAdmin(
        Request $request
    ): JsonResponse {
        $data = $request->validate([
            'status' =>
                'nullable|in:all,pending,processing,succeeded,failed,unknown,rejected',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $query = Refund::with('payment.booking')
            ->orderByDesc('id');

        $status = $data['status'] ?? 'all';

        if ($status !== 'all') {
            $query->where('status', $status);
        }

        $refunds = $query->paginate(
            (int) ($data['per_page'] ?? 20)
        );

        $refunds->through(
            fn (Refund $refund) =>
                $this->serialize($refund, true)
        );

        return response()->json(
            array_merge($refunds->toArray(), [
                'demo_mode' =>
                    \App\Services\RefundDemo::enabled(),
            ])
        )->header('Cache-Control', 'no-store');
    }

    // Admin: refund details.
    public function showAdmin(int $id): JsonResponse
    {
        $refund = Refund::with('payment.booking')
            ->findOrFail($id);

        return response()->json([
            'refund' => $this->serialize($refund, true),
        ])->header('Cache-Control', 'no-store');
    }

    // Admin: approve refund.
    public function approve(
        Request $request,
        int $id
    ): JsonResponse {
        $data = $request->validate([
            'note' => 'nullable|string|max:1000',
        ]);

        $refund = $this->service->approveRefund(
            $request->user(),
            $id,
            $data['note'] ?? null
        );

        return response()->json([
            'message' => 'Refund status updated.',
            'refund' => $this->serialize(
                $refund->load('payment.booking'),
                true
            ),
        ]);
    }

    // Admin: reject refund.
    public function reject(
        Request $request,
        int $id
    ): JsonResponse {
        $data = $request->validate([
            'note' => 'required|string|max:1000',
        ]);

        $refund = $this->service->rejectRefund(
            $request->user(),
            $id,
            $data['note']
        );

        return response()->json([
            'message' => 'Refund status updated.',
            'refund' => $this->serialize(
                $refund->load('payment.booking'),
                true
            ),
        ]);
    }
}