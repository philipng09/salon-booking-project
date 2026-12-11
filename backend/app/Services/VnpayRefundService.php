<?php

namespace App\Services;

use App\Models\Payment;
use RuntimeException;

class VnpayRefundService
{
    private const REQUEST_FIELDS = [
        'vnp_RequestId',
        'vnp_Version',
        'vnp_Command',
        'vnp_TmnCode',
        'vnp_TransactionType',
        'vnp_TxnRef',
        'vnp_Amount',
        'vnp_TransactionNo',
        'vnp_TransactionDate',
        'vnp_CreateBy',
        'vnp_CreateDate',
        'vnp_IpAddr',
        'vnp_OrderInfo',
    ];

    private const RESPONSE_FIELDS = [
        'vnp_ResponseId',
        'vnp_Command',
        'vnp_ResponseCode',
        'vnp_Message',
        'vnp_TmnCode',
        'vnp_TxnRef',
        'vnp_Amount',
        'vnp_BankCode',
        'vnp_PayDate',
        'vnp_TransactionNo',
        'vnp_TransactionType',
        'vnp_TransactionStatus',
        'vnp_OrderInfo',
    ];

    public function __construct(
        private VnpayService $vnpay
    ) {
    }

    private function sign(array $data, array $fields): string
    {
        $secret = config('vnpay.hash_secret');

        if (!is_string($secret) || $secret === '') {
            throw new RuntimeException('Missing VNPAY secret.');
        }

        $values = [];

        foreach ($fields as $field) {
            $value = $data[$field] ?? '';

            if (!is_string($value) && !is_int($value)) {
                throw new RuntimeException('Invalid VNPAY field.');
            }

            $values[] = (string) $value;
        }

        return hash_hmac(
            'sha512',
            implode('|', $values),
            $secret
        );
    }

    private function amount(Payment $payment): string
    {
        $amount = (string) $payment->amount;

        if (!preg_match('/^\d{1,10}\.\d{2}$/', $amount)) {
            throw new RuntimeException('Invalid amount.');
        }

        $minor = ltrim(str_replace('.', '', $amount), '0');

        if ($minor === '') {
            throw new RuntimeException('Invalid refund amount.');
        }

        return $minor;
    }

    public function buildRefundRequest(
        Payment $payment,
        string $requestId,
        int $adminId
    ): array {
        if (
            $payment->method !== 'vnpay'
            || $payment->status !== 'paid'
            || !$payment->paid_at
            || !$payment->order_code
            || !preg_match(
                '/^[1-9]\d{0,14}$/',
                (string) $payment->transaction_ref
            )
        ) {
            throw new RuntimeException('Payment is not refundable.');
        }

        if (
            !preg_match('/^[a-zA-Z0-9]{1,32}$/', $requestId)
            || $adminId <= 0
        ) {
            throw new RuntimeException('Invalid refund request.');
        }

        if (
            config('vnpay.version') !== '2.1.0'
            || !preg_match(
                '/^[a-zA-Z0-9]{8}$/',
                (string) config('vnpay.tmn_code')
            )
            || !filter_var(
                config('vnpay.query_ip'),
                FILTER_VALIDATE_IP
            )
        ) {
            throw new RuntimeException('Invalid VNPAY configuration.');
        }

        $data = [
            'vnp_RequestId' => $requestId,
            'vnp_Version' => config('vnpay.version'),
            'vnp_Command' => 'refund',
            'vnp_TmnCode' => config('vnpay.tmn_code'),
            'vnp_TransactionType' => '02',
            'vnp_TxnRef' => (string) $payment->order_code,
            'vnp_Amount' => $this->amount($payment),
            'vnp_TransactionNo' => (string) $payment->transaction_ref,
            'vnp_TransactionDate' =>
                $this->vnpay->getTransactionDate($payment),
            'vnp_CreateBy' => 'admin'.$adminId,
            'vnp_CreateDate' =>
                now(config('vnpay.timezone'))->format('YmdHis'),
            'vnp_IpAddr' => config('vnpay.query_ip'),
            'vnp_OrderInfo' =>
                'Hoan tien giao dich '.$payment->order_code,
        ];

        $data['vnp_SecureHash'] = $this->sign(
            $data,
            self::REQUEST_FIELDS
        );

        return $data;
    }

    public function verifyRefundResponse(array $data): bool
    {
        $signature = $data['vnp_SecureHash'] ?? '';

        if (
            !is_string($signature)
            || !preg_match('/^[a-fA-F0-9]{128}$/', $signature)
        ) {
            return false;
        }

        try {
            return hash_equals(
                $this->sign($data, self::RESPONSE_FIELDS),
                strtolower($signature)
            );
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function classifyResponse(
        array $data,
        Payment $payment
    ): string {
        if (!$this->verifyRefundResponse($data)) {
            return 'unknown';
        }

        if (
            ($data['vnp_Command'] ?? null) !== 'refund'
            || ($data['vnp_TmnCode'] ?? null)
                !== config('vnpay.tmn_code')
            || (string) ($data['vnp_TxnRef'] ?? '')
                !== (string) $payment->order_code
            || (string) ($data['vnp_Amount'] ?? '')
                !== $this->amount($payment)
            || (string) ($data['vnp_TransactionType'] ?? '') !== '02'
        ) {
            return 'unknown';
        }

        if ((string) ($data['vnp_ResponseCode'] ?? '') !== '00') {
            return 'unknown';
        }

        $status = (string) ($data['vnp_TransactionStatus'] ?? '');

        if (in_array($status, ['05', '06'], true)) {
            return 'processing';
        }

        if ($status === '09') {
            return 'failed';
        }

        if (
            $status === '00'
            && preg_match(
                '/^[1-9]\d{0,14}$/',
                (string) ($data['vnp_TransactionNo'] ?? '')
            )
            && (string) $data['vnp_TransactionNo']
                !== (string) $payment->transaction_ref
        ) {
            return 'succeeded';
        }

        return 'unknown';
    }

    public function submit(
        Payment $payment,
        string $requestId,
        int $adminId
    ): array {
        $url = config('vnpay.query_url');

        if (
            !app()->environment('local', 'testing')
            || $url !== 'https://sandbox.vnpayment.vn/merchant_webapi/api/transaction'
        ) {
            throw new RuntimeException(
                'Refund submission is restricted to Sandbox development.'
            );
        }

        $request = $this->buildRefundRequest(
            $payment,
            $requestId,
            $adminId
        );

        $unknown = [
            'status' => 'unknown',
            'verified' => false,
            'response_code' => null,
            'gateway_status' => null,
            'transaction_ref' => null,
        ];

        try {
            $response = \Illuminate\Support\Facades\Http::acceptJson()
                ->asJson()
                ->connectTimeout(5)
                ->timeout((int) config('vnpay.query_timeout', 15))
                ->withOptions(['allow_redirects' => false])
                ->post($url, $request);

            $data = $response->json();

            if (!$response->successful() || !is_array($data)) {
                return $unknown;
            }

            $status = $this->classifyResponse($data, $payment);

            if ($status === 'unknown') {
                $code = $data['vnp_ResponseCode'] ?? null;

                $unknown['response_code'] =
                    is_string($code)
                    && preg_match('/^\d{2}$/', $code)
                        ? $code
                        : null;

                return $unknown;
            }

            return [
                'status' => $status,
                'verified' => true,
                'response_code' => $data['vnp_ResponseCode'],
                'gateway_status' => $data['vnp_TransactionStatus'],
                'transaction_ref' => $data['vnp_TransactionNo'] ?? null,
            ];

        } catch (\Throwable $e) {
            return $unknown;
        }
    }
}