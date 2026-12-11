<?php

namespace App\Services;

use App\Models\Payment;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DemoRefundGateway extends VnpayRefundService
{
    public function buildRefundRequest(
        Payment $payment,
        string $requestId,
        int $adminId
    ): array {
        RefundDemo::assertSafe();

        if (
            $payment->method !== 'vnpay'
            || $payment->status !== 'paid'
            || !$payment->paid_at
            || $payment->checkout_url
                !== 'https://example.test/ng33-demo'
            || (float) $payment->amount <= 0
            || !preg_match('/^[a-f0-9]{32}$/', $requestId)
            || $adminId <= 0
        ) {
            throw new RuntimeException(
                'Invalid simulated payment.'
            );
        }

        return [
            'mode' => 'demo',
            'request_id' => $requestId,
            'amount' => $payment->amount,
        ];
    }

    public function submit(
        Payment $payment,
        string $requestId,
        int $adminId
    ): array {
        $this->buildRefundRequest(
            $payment,
            $requestId,
            $adminId
        );

        if (DB::transactionLevel() !== 0) {
            throw new RuntimeException(
                'Demo submission inside transaction.'
            );
        }

        // Simulation only. No external HTTP request.
        return [
            'status' => 'succeeded',
            'verified' => true,
            'response_code' => 'DEMO',
            'gateway_status' => 'DEMO',
            'transaction_ref' =>
                'DEMO-'.substr($requestId, 0, 24),
        ];
    }
}