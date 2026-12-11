<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Services\VnpayService;
use App\Services\VnpayRefundService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class VnpayRefundServiceTest extends TestCase
{
    private Payment $payment;
    private VnpayRefundService $service;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'vnpay.tmn_code' => 'TEST0001',
            'vnpay.hash_secret' => 'refund-test-secret',
            'vnpay.version' => '2.1.0',
            'vnpay.timezone' => 'Asia/Ho_Chi_Minh',
            'vnpay.query_ip' => '127.0.0.1',
            'vnpay.query_url' =>
                'https://sandbox.vnpayment.vn/merchant_webapi/api/transaction',
        ]);

        Http::preventStrayRequests();

        $this->payment = new Payment([
            'method' => 'vnpay',
            'status' => 'paid',
            'amount' => '850000.00',
            'order_code' => 100,
            'transaction_ref' => '12345678',
            'paid_at' => now(),
        ]);

        $vnpay = $this->mock(VnpayService::class);

        $vnpay->shouldReceive('getTransactionDate')
            ->andReturn('20261210161146');

        $this->service = new VnpayRefundService($vnpay);
    }

    private function gatewayResponse(
        string $status = '00',
        string $amount = '85000000'
    ): array {
        $data = [
            'vnp_ResponseId' => 'REFUNDTEST01',
            'vnp_Command' => 'refund',
            'vnp_ResponseCode' => '00',
            'vnp_Message' => 'Success',
            'vnp_TmnCode' => 'TEST0001',
            'vnp_TxnRef' => '100',
            'vnp_Amount' => $amount,
            'vnp_BankCode' => 'NCB',
            'vnp_PayDate' => '20261211130000',
            'vnp_TransactionNo' => '12345679',
            'vnp_TransactionType' => '02',
            'vnp_TransactionStatus' => $status,
            'vnp_OrderInfo' => 'Hoan tien giao dich 100',
        ];

        $data['vnp_SecureHash'] = hash_hmac(
            'sha512',
            implode('|', array_values($data)),
            'refund-test-secret'
        );

        return $data;
    }

    public function test_full_refund_request(): void
    {
        $data = $this->service->buildRefundRequest(
            $this->payment,
            'REFUND100',
            1
        );

        $this->assertSame('refund', $data['vnp_Command']);
        $this->assertSame('02', $data['vnp_TransactionType']);
        $this->assertSame('85000000', $data['vnp_Amount']);
        $this->assertSame('12345678', $data['vnp_TransactionNo']);
        $this->assertSame('20261210161146', $data['vnp_TransactionDate']);

        $hash = $data['vnp_SecureHash'];
        unset($data['vnp_SecureHash']);

        $this->assertSame(
            hash_hmac(
                'sha512',
                implode('|', array_values($data)),
                'refund-test-secret'
            ),
            $hash
        );
    }

    public function test_valid_success_response(): void
    {
        $data = $this->gatewayResponse();

        $this->assertTrue(
            $this->service->verifyRefundResponse($data)
        );

        $this->assertSame(
            'succeeded',
            $this->service->classifyResponse($data, $this->payment)
        );
    }

    public function test_processing_response(): void
    {
        foreach (['05', '06'] as $status) {
            $this->assertSame(
                'processing',
                $this->service->classifyResponse(
                    $this->gatewayResponse($status),
                    $this->payment
                )
            );
        }
    }

    public function test_rejected_gateway_status(): void
    {
        $this->assertSame(
            'failed',
            $this->service->classifyResponse(
                $this->gatewayResponse('09'),
                $this->payment
            )
        );
    }

    public function test_invalid_signature_is_unknown(): void
    {
        $data = $this->gatewayResponse();
        $data['vnp_Message'] = 'Tampered';

        $this->assertFalse(
            $this->service->verifyRefundResponse($data)
        );

        $this->assertSame(
            'unknown',
            $this->service->classifyResponse($data, $this->payment)
        );
    }

    public function test_wrong_amount_is_unknown(): void
    {
        $data = $this->gatewayResponse('00', '100');

        $this->assertTrue(
            $this->service->verifyRefundResponse($data)
        );

        $this->assertSame(
            'unknown',
            $this->service->classifyResponse($data, $this->payment)
        );
    }

    public function test_unsigned_error_99_is_unknown(): void
    {
        Http::fake([
            config('vnpay.query_url') => Http::response([
                'vnp_ResponseCode' => '99',
                'vnp_Message' => 'Unexpected error',
            ], 200),
        ]);

        $result = $this->service->submit(
            $this->payment,
            'REFUND100',
            1
        );

        $this->assertSame('unknown', $result['status']);
        $this->assertFalse($result['verified']);
        $this->assertSame('99', $result['response_code']);

        Http::assertSentCount(1);
    }

    public function test_successful_http_response(): void
    {
        Http::fake([
            config('vnpay.query_url') =>
                Http::response($this->gatewayResponse(), 200),
        ]);

        $result = $this->service->submit(
            $this->payment,
            'REFUND100',
            1
        );

        $this->assertSame('succeeded', $result['status']);
        $this->assertTrue($result['verified']);
        $this->assertSame('12345679', $result['transaction_ref']);

        Http::assertSentCount(1);
    }

    public function test_network_failure_is_not_retried(): void
    {
        $attempts = 0;

        Http::fake(function () use (&$attempts) {
            $attempts++;

            throw new \Illuminate\Http\Client\ConnectionException(
                'Simulated timeout'
            );
        });

        $result = $this->service->submit(
            $this->payment,
            'REFUND100',
            1
        );

        $this->assertSame('unknown', $result['status']);
        $this->assertFalse($result['verified']);
        $this->assertSame(1, $attempts);
    }

    public function test_unpaid_payment_is_rejected(): void
    {
        $this->payment->status = 'pending';

        $this->expectException(\RuntimeException::class);

        $this->service->buildRefundRequest(
            $this->payment,
            'REFUND100',
            1
        );
    }
}