<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Salon;
use App\Models\User;
use App\Services\RefundService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class RefundServiceTest extends TestCase
{
    private User $customer;
    private User $admin;
    private Booking $booking;
    private Payment $payment;
    private RefundService $service;

    protected function setUp(): void
    {
        parent::setUp();

        // NG33 - Isolated MySQL opt-in.
        $mysqlMode = getenv('NG33_MYSQL_TEST') === '1';

        if (
            !app()->environment('testing')
            || config('session.driver') !== 'array'
            || config('cache.default') !== 'array'
        ) {
            throw new RuntimeException(
                'Unsafe NG33 test environment.'
            );
        }

        if ($mysqlMode) {
            if (
                config('database.default') !== 'mysql'
                || config('database.connections.mysql.database')
                    !== 'salonbook_ng33_test'
                || filled(config('database.connections.mysql.url'))
                || !in_array(
                    config('database.connections.mysql.host'),
                    ['127.0.0.1', 'localhost'],
                    true
                )
            ) {
                throw new RuntimeException(
                    'Unsafe NG33 MySQL configuration.'
                );
            }

            if (
                DB::connection()->getDriverName() !== 'mysql'
                || DB::selectOne('SELECT DATABASE() AS db')->db
                    !== 'salonbook_ng33_test'
            ) {
                throw new RuntimeException(
                    'Wrong physical NG33 database.'
                );
            }

        } else {
            if (
                config('database.default') !== 'sqlite'
                || config('database.connections.sqlite.database')
                    !== ':memory:'
                || filled(config('database.connections.sqlite.url'))
                || DB::connection()->getDriverName() !== 'sqlite'
                || DB::connection()->getDatabaseName() !== ':memory:'
            ) {
                throw new RuntimeException(
                    'NG33 requires SQLite in-memory.'
                );
            }
        }

        Http::preventStrayRequests();
        Http::fake();

        if ($mysqlMode) {
            // Dedicated disposable database only.
            // Do not wrap approval tests in an outer transaction.
            $this->assertSame(
                0,
                Artisan::call('migrate:fresh', [
                    '--database' => 'mysql',
                    '--force' => true,
                ])
            );
        } else {
            $this->assertSame(
                0,
                Artisan::call('migrate', [
                    '--database' => 'sqlite',
                    '--force' => true,
                ])
            );
        }

        config([
            'vnpay.reconcile_enabled' => false,
            'vnpay.timezone' => 'Asia/Ho_Chi_Minh',
        ]);

        $this->service = app(RefundService::class);

        $owner = $this->createUser('salon_owner');

        $this->customer = $this->createUser('customer');
        $this->admin = $this->createUser('admin');

        $salon = Salon::create([
            'owner_id' => $owner->id,
            'name' => 'NG33 Test Salon',
            'address' => 'Test Address',
            'status' => 'active',
        ]);

        $this->booking = Booking::create([
            'user_id' => $this->customer->id,
            'salon_id' => $salon->id,
            'booking_date' => now('Asia/Ho_Chi_Minh')
                ->addDays(2)->toDateString(),
            'start_time' => '10:00:00',
            'end_time' => '11:00:00',
            'total_price' => 550000,
            'status' => 'confirmed',
            'expires_at' => null,
        ]);

        $this->payment = Payment::create([
            'booking_id' => $this->booking->id,
            'method' => 'vnpay',
            'payment_method' => 'vnpay',
            'amount' => 550000,
            'status' => 'paid',
            'order_code' => 33001,
            'transaction_ref' => '12345678',
            'checkout_url' => 'https://example.test/payment',
            'paid_at' => now(),
        ]);
    }

    private function createUser(string $role): User
    {
        return User::create([
            'full_name' => 'NG33 Test User',
            'email' => Str::uuid().'@example.test',
            'password_hash' => Hash::make('test-password'),
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function requestRefund(): Refund
    {
        return $this->service->requestRefund(
            $this->customer,
            $this->booking->id,
            'Customer cancellation request'
        );
    }

    public function test_customer_can_request_full_refund(): void
    {
        $refund = $this->requestRefund();

        $this->assertSame('pending', $refund->status);
        $this->assertSame('550000.00', $refund->amount);
        $this->assertEquals(
            $this->payment->id,
            $refund->payment_id
        );
        $this->assertEquals(
            $this->customer->id,
            $refund->requested_by
        );

        $this->assertSame(
            'confirmed',
            $this->booking->fresh()->status
        );

        $this->assertSame(
            'paid',
            $this->payment->fresh()->status
        );

        $this->assertDatabaseCount('refunds', 1);

        Http::assertNothingSent();
    }

    public function test_duplicate_request_returns_existing_refund(): void
    {
        $first = $this->requestRefund();
        $second = $this->requestRefund();

        $this->assertSame($first->id, $second->id);
        $this->assertDatabaseCount('refunds', 1);

        Http::assertNothingSent();
    }

    public function test_customer_cannot_request_another_booking(): void
    {
        $other = $this->createUser('customer');

        $this->expectException(
            ModelNotFoundException::class
        );

        $this->service->requestRefund(
            $other,
            $this->booking->id,
            'Unauthorized request'
        );
    }

    public function test_admin_cannot_request_as_customer(): void
    {
        $this->expectException(
            AuthorizationException::class
        );

        $this->service->requestRefund(
            $this->admin,
            $this->booking->id,
            'Invalid request'
        );
    }

    public function test_unpaid_payment_cannot_be_refunded(): void
    {
        $this->payment->update([
            'status' => 'pending',
            'paid_at' => null,
        ]);

        $this->expectException(
            ValidationException::class
        );

        $this->requestRefund();
    }

    public function test_cash_payment_cannot_use_vnpay_refund(): void
    {
        $this->payment->update([
            'method' => 'cash',
            'payment_method' => 'cash',
        ]);

        $this->expectException(
            ValidationException::class
        );

        $this->requestRefund();
    }

    public function test_completed_booking_cannot_be_refunded(): void
    {
        $this->booking->update([
            'status' => 'completed',
        ]);

        $this->expectException(
            ValidationException::class
        );

        $this->requestRefund();
    }

    public function test_cancelled_booking_cannot_use_customer_request(): void
    {
        $this->booking->update([
            'status' => 'cancelled',
        ]);

        $this->expectException(
            ValidationException::class
        );

        $this->requestRefund();
    }

    public function test_booking_within_two_hours_is_rejected(): void
    {
        $time = now('Asia/Ho_Chi_Minh')->addHour();

        $this->booking->update([
            'booking_date' => $time->toDateString(),
            'start_time' => $time->format('H:i:s'),
            'end_time' => $time->copy()
                ->addHour()->format('H:i:s'),
        ]);

        $this->expectException(
            ValidationException::class
        );

        $this->requestRefund();
    }

    public function test_empty_refund_reason_is_rejected(): void
    {
        $this->expectException(
            ValidationException::class
        );

        $this->service->requestRefund(
            $this->customer,
            $this->booking->id,
            '   '
        );
    }

    public function test_multiple_paid_payments_require_manual_review(): void
    {
        Payment::create([
            'booking_id' => $this->booking->id,
            'method' => 'vnpay',
            'payment_method' => 'vnpay',
            'amount' => 550000,
            'status' => 'paid',
            'order_code' => 33002,
            'transaction_ref' => '12345679',
            'paid_at' => now(),
        ]);

        $this->expectException(
            ValidationException::class
        );

        $this->requestRefund();
    }

    public function test_another_pending_payment_blocks_refund(): void
    {
        Payment::create([
            'booking_id' => $this->booking->id,
            'method' => 'vnpay',
            'payment_method' => 'vnpay',
            'amount' => 550000,
            'status' => 'pending',
            'order_code' => 33003,
        ]);

        $this->expectException(
            ValidationException::class
        );

        $this->requestRefund();
    }

    public function test_admin_can_reject_pending_refund(): void
    {
        $refund = $this->requestRefund();

        $result = $this->service->rejectRefund(
            $this->admin,
            $refund->id,
            'Request rejected after review'
        );

        $this->assertSame('rejected', $result->status);

        $this->assertSame(
            'Request rejected after review',
            $result->admin_note
        );

        $this->assertSame(
            'confirmed',
            $this->booking->fresh()->status
        );

        $this->assertSame(
            'paid',
            $this->payment->fresh()->status
        );

        Http::assertNothingSent();
    }

    public function test_customer_cannot_reject_refund(): void
    {
        $refund = $this->requestRefund();

        $this->expectException(
            AuthorizationException::class
        );

        $this->service->rejectRefund(
            $this->customer,
            $refund->id,
            'Unauthorized rejection'
        );
    }

    public function test_processing_refund_cannot_be_rejected(): void
    {
        $refund = $this->requestRefund();

        $refund->update([
            'status' => 'processing',
        ]);

        $this->expectException(
            ValidationException::class
        );

        $this->service->rejectRefund(
            $this->admin,
            $refund->id,
            'Invalid rejection'
        );
    }

    public function test_repeated_rejection_is_idempotent(): void
    {
        $refund = $this->requestRefund();

        $this->service->rejectRefund(
            $this->admin,
            $refund->id,
            'Original rejection'
        );

        $result = $this->service->rejectRefund(
            $this->admin,
            $refund->id,
            'Repeated rejection'
        );

        $this->assertSame('rejected', $result->status);

        $this->assertSame(
            'Original rejection',
            $result->admin_note
        );

        $this->assertDatabaseCount('refunds', 1);

        Http::assertNothingSent();
    }

    // NG33 - Approval tests.

    private function mockRefundGateway(
        string $status = 'succeeded',
        bool $verified = true,
        int $submissions = 1
    ): void {
        $gateway = $this->mock(
            \App\Services\VnpayRefundService::class
        );

        $gateway->shouldReceive('buildRefundRequest')
            ->andReturn([]);

        $gateway->shouldReceive('submit')
            ->times($submissions)
            ->andReturnUsing(function () use (
                $status,
                $verified
            ) {
                $this->assertSame(
                    0,
                    DB::transactionLevel()
                );

                $this->assertSame(
                    'cancelled',
                    $this->booking->fresh()->status
                );

                return [
                    'status' => $status,
                    'verified' => $verified,
                    'response_code' => $verified ? '00' : '99',
                    'gateway_status' => $verified ? '00' : null,
                    'transaction_ref' => $verified
                        ? '12345679'
                        : null,
                ];
            });
    }

    public function test_admin_can_approve_refund(): void
    {
        $refund = $this->requestRefund();

        $this->mockRefundGateway();

        $result = $this->service->approveRefund(
            $this->admin,
            $refund->id,
            'Approved for full refund'
        );

        $this->assertSame('succeeded', $result->status);

        $this->assertEquals(
            $this->admin->id,
            $result->approved_by
        );

        $this->assertNotNull($result->approved_at);
        $this->assertNotNull($result->submitted_at);
        $this->assertNotNull($result->refunded_at);
        $this->assertNotNull($result->request_id);

        $this->assertSame(
            'cancelled',
            $this->booking->fresh()->status
        );

        $this->assertSame(
            'paid',
            $this->payment->fresh()->status
        );

        $this->assertDatabaseCount('refunds', 1);

        Http::assertNothingSent();
    }

    public function test_customer_cannot_approve_refund(): void
    {
        $refund = $this->requestRefund();

        $this->mockRefundGateway('succeeded', true, 0);

        $this->expectException(
            AuthorizationException::class
        );

        $this->service->approveRefund(
            $this->customer,
            $refund->id
        );
    }

    public function test_inactive_admin_cannot_approve_refund(): void
    {
        $refund = $this->requestRefund();

        $this->admin->status = 'inactive';

        $this->mockRefundGateway('succeeded', true, 0);

        $this->expectException(
            AuthorizationException::class
        );

        $this->service->approveRefund(
            $this->admin,
            $refund->id
        );
    }

    public function test_repeated_approval_submits_only_once(): void
    {
        $refund = $this->requestRefund();

        $this->mockRefundGateway('succeeded', true, 1);

        $first = $this->service->approveRefund(
            $this->admin,
            $refund->id
        );

        $second = $this->service->approveRefund(
            $this->admin,
            $refund->id
        );

        $this->assertSame('succeeded', $second->status);

        $this->assertSame(
            $first->request_id,
            $second->request_id
        );

        $this->assertDatabaseCount('refunds', 1);
    }

    public function test_completed_booking_blocks_approval(): void
    {
        $refund = $this->requestRefund();

        $this->booking->update([
            'status' => 'completed',
        ]);

        $this->mockRefundGateway('succeeded', true, 0);

        $this->expectException(
            ValidationException::class
        );

        $this->service->approveRefund(
            $this->admin,
            $refund->id
        );
    }

    public function test_changed_payment_amount_blocks_approval(): void
    {
        $refund = $this->requestRefund();

        $this->payment->update([
            'amount' => 600000,
        ]);

        $this->mockRefundGateway('succeeded', true, 0);

        $this->expectException(
            ValidationException::class
        );

        $this->service->approveRefund(
            $this->admin,
            $refund->id
        );
    }

    public function test_invalid_gateway_request_preserves_booking(): void
    {
        $refund = $this->requestRefund();

        $gateway = $this->mock(
            \App\Services\VnpayRefundService::class
        );

        $gateway->shouldReceive('buildRefundRequest')
            ->once()
            ->andThrow(new RuntimeException(
                'Invalid original transaction'
            ));

        $gateway->shouldReceive('submit')->never();

        try {
            $this->service->approveRefund(
                $this->admin,
                $refund->id
            );

            $this->fail('Expected validation failure.');

        } catch (RuntimeException $e) {
            $this->assertSame(
                'Invalid original transaction',
                $e->getMessage()
            );
        }

        $this->assertSame(
            'pending',
            $refund->fresh()->status
        );

        $this->assertSame(
            'confirmed',
            $this->booking->fresh()->status
        );

        $this->assertNull(
            $refund->fresh()->request_id
        );
    }

    public function test_unknown_refund_is_not_resubmitted(): void
    {
        $refund = $this->requestRefund();

        $this->mockRefundGateway('unknown', false, 1);

        $first = $this->service->approveRefund(
            $this->admin,
            $refund->id
        );

        $second = $this->service->approveRefund(
            $this->admin,
            $refund->id
        );

        $this->assertSame('unknown', $first->status);
        $this->assertSame('unknown', $second->status);

        $this->assertNull($second->refunded_at);

        $this->assertSame(
            'cancelled',
            $this->booking->fresh()->status
        );

        $this->assertSame(
            'paid',
            $this->payment->fresh()->status
        );
    }

    public function test_processing_refund_is_not_resubmitted(): void
    {
        $refund = $this->requestRefund();

        $this->mockRefundGateway('processing', true, 1);

        $first = $this->service->approveRefund(
            $this->admin,
            $refund->id
        );

        $second = $this->service->approveRefund(
            $this->admin,
            $refund->id
        );

        $this->assertSame('processing', $first->status);
        $this->assertSame('processing', $second->status);
        $this->assertNull($second->refunded_at);
    }

    public function test_failed_refund_preserves_financial_history(): void
    {
        $refund = $this->requestRefund();

        $this->mockRefundGateway('failed', true, 1);

        $result = $this->service->approveRefund(
            $this->admin,
            $refund->id
        );

        $this->assertSame('failed', $result->status);
        $this->assertNull($result->refunded_at);

        $this->assertSame(
            'paid',
            $this->payment->fresh()->status
        );

        $this->assertSame(
            'cancelled',
            $this->booking->fresh()->status
        );
    }

    public function test_rejected_refund_cannot_be_submitted(): void
    {
        $refund = $this->requestRefund();

        $this->service->rejectRefund(
            $this->admin,
            $refund->id,
            'Rejected request'
        );

        $this->mockRefundGateway('succeeded', true, 0);

        $result = $this->service->approveRefund(
            $this->admin,
            $refund->id
        );

        $this->assertSame('rejected', $result->status);

        $this->assertSame(
            'confirmed',
            $this->booking->fresh()->status
        );
    }

    public function test_approval_releases_voucher_only_once(): void
    {
        $voucherId = DB::table('vouchers')->insertGetId([
            'salon_id' => $this->booking->salon_id,
            'code' => 'NG33TEST',
            'name' => 'NG33 Refund Voucher',
            'discount_type' => 'fixed',
            'discount_value' => 50000,
            'min_order_value' => 0,
            'usage_limit' => 100,
            'used_count' => 3,
            'starts_at' => now()->subDays(7),
            'expires_at' => now()->addDays(7),
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->booking->update([
            'voucher_id' => $voucherId,
        ]);

        $refund = $this->requestRefund();

        $this->mockRefundGateway('succeeded', true, 1);

        $this->service->approveRefund(
            $this->admin,
            $refund->id
        );

        $this->service->approveRefund(
            $this->admin,
            $refund->id
        );

        $this->assertEquals(
            2,
            DB::table('vouchers')
                ->where('id', $voucherId)
                ->value('used_count')
        );
    }

    public function test_owner_cannot_complete_booking_with_pending_refund(): void
    {
        $this->requestRefund();

        $owner = User::findOrFail(
            $this->booking->salon->owner_id
        );

        $this->actingAs($owner)
            ->patchJson(
                route('owner.bookings.status', [
                    'id' => $this->booking->id,
                ]),
                ['status' => 'completed']
            )
            ->assertStatus(422);

        $this->assertSame(
            'confirmed',
            $this->booking->fresh()->status
        );
    }

    public function test_owner_can_complete_booking_after_refund_rejected(): void
    {
        $refund = $this->requestRefund();

        $this->service->rejectRefund(
            $this->admin,
            $refund->id,
            'Rejected after review'
        );

        $owner = User::findOrFail(
            $this->booking->salon->owner_id
        );

        $this->actingAs($owner)
            ->patchJson(
                route('owner.bookings.status', [
                    'id' => $this->booking->id,
                ]),
                ['status' => 'completed']
            )
            ->assertOk();

        $this->assertSame(
            'completed',
            $this->booking->fresh()->status
        );
    }

    public function test_approval_is_disabled_outside_testing(): void
    {
        $refund = $this->requestRefund();

        $this->mockRefundGateway('succeeded', true, 0);

        $originalEnvironment = app()->environment();

        app()->instance('env', 'local');

        try {
            $this->expectException(
                ValidationException::class
            );

            $this->service->approveRefund(
                $this->admin,
                $refund->id
            );
        } finally {
            app()->instance(
                'env',
                $originalEnvironment
            );
        }
    }

    // NG33 - Refund API integration tests.

    public function test_api_customer_can_create_refund(): void
    {
        $this->actingAs($this->customer)
            ->postJson(
                route('refunds.customer.store', [
                    'id' => $this->booking->id,
                ]),
                [
                    'reason' => 'Customer cancellation',
                    'amount' => 1,
                ]
            )
            ->assertCreated()
            ->assertJsonPath('refund.status', 'pending')
            ->assertJsonPath('refund.amount', '550000.00');

        $this->assertDatabaseCount('refunds', 1);

        Http::assertNothingSent();
    }

    public function test_api_duplicate_request_is_idempotent(): void
    {
        $url = route('refunds.customer.store', [
            'id' => $this->booking->id,
        ]);

        $first = $this->actingAs($this->customer)
            ->postJson($url, [
                'reason' => 'Original request',
            ])
            ->assertCreated();

        $second = $this->postJson($url, [
            'reason' => 'Repeated request',
        ])->assertOk();

        $this->assertSame(
            $first->json('refund.id'),
            $second->json('refund.id')
        );

        $this->assertDatabaseCount('refunds', 1);

        Http::assertNothingSent();
    }

    public function test_api_customer_can_view_own_refund(): void
    {
        $refund = $this->requestRefund();

        $response = $this->actingAs($this->customer)
            ->getJson(
                route('refunds.customer.show', [
                    'id' => $this->booking->id,
                ])
            )
            ->assertOk()
            ->assertJsonPath('refunds.0.id', $refund->id)
            ->assertJsonPath('refunds.0.status', 'pending');

        $this->assertArrayNotHasKey(
            'request_id',
            $response->json('refunds.0')
        );

        $this->assertArrayNotHasKey(
            'admin_note',
            $response->json('refunds.0')
        );
    }

    public function test_api_customer_cannot_view_another_refund(): void
    {
        $this->requestRefund();

        $other = $this->createUser('customer');

        $this->actingAs($other)
            ->getJson(
                route('refunds.customer.show', [
                    'id' => $this->booking->id,
                ])
            )
            ->assertNotFound();
    }

    public function test_api_customer_cannot_request_another_booking(): void
    {
        $other = $this->createUser('customer');

        $this->actingAs($other)
            ->postJson(
                route('refunds.customer.store', [
                    'id' => $this->booking->id,
                ]),
                ['reason' => 'Invalid booking']
            )
            ->assertNotFound();

        $this->assertDatabaseCount('refunds', 0);
    }

    public function test_api_guest_cannot_access_refunds(): void
    {
        $this->getJson(
            route('refunds.customer.show', [
                'id' => $this->booking->id,
            ])
        )->assertUnauthorized();

        $this->getJson(
            route('admin.refunds.index')
        )->assertUnauthorized();
    }

    public function test_api_customer_cannot_access_admin_refunds(): void
    {
        $refund = $this->requestRefund();

        $this->actingAs($this->customer)
            ->getJson(
                route('admin.refunds.index')
            )
            ->assertForbidden();

        $this->postJson(
            route('admin.refunds.approve', [
                'id' => $refund->id,
            ])
        )->assertForbidden();

        $this->postJson(
            route('admin.refunds.reject', [
                'id' => $refund->id,
            ]),
            ['note' => 'Unauthorized']
        )->assertForbidden();

        $this->assertSame(
            'pending',
            $refund->fresh()->status
        );

        Http::assertNothingSent();
    }

    public function test_api_owner_cannot_access_admin_refunds(): void
    {
        $owner = User::findOrFail(
            $this->booking->salon->owner_id
        );

        $this->actingAs($owner)
            ->getJson(
                route('admin.refunds.index')
            )
            ->assertForbidden();
    }

    public function test_api_admin_can_list_and_view_refunds(): void
    {
        $refund = $this->requestRefund();

        $this->actingAs($this->admin)
            ->getJson(
                route('admin.refunds.index')
                .'?status=pending&per_page=10'
            )
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $refund->id);

        $this->getJson(
            route('admin.refunds.show', [
                'id' => $refund->id,
            ])
        )
            ->assertOk()
            ->assertJsonPath('refund.id', $refund->id)
            ->assertJsonPath('refund.status', 'pending');

        $this->getJson(
            route('admin.refunds.index')
            .'?status=succeeded'
        )
            ->assertOk()
            ->assertJsonPath('total', 0);
    }

    public function test_api_admin_can_approve_refund(): void
    {
        $refund = $this->requestRefund();

        $this->mockRefundGateway();

        $this->actingAs($this->admin)
            ->postJson(
                route('admin.refunds.approve', [
                    'id' => $refund->id,
                ]),
                ['note' => 'Approved']
            )
            ->assertOk()
            ->assertJsonPath(
                'refund.status',
                'succeeded'
            )
            ->assertJsonPath(
                'refund.booking_status',
                'cancelled'
            );

        $this->assertSame(
            'succeeded',
            $refund->fresh()->status
        );

        Http::assertNothingSent();
    }

    public function test_api_admin_can_reject_refund(): void
    {
        $refund = $this->requestRefund();

        $this->actingAs($this->admin)
            ->postJson(
                route('admin.refunds.reject', [
                    'id' => $refund->id,
                ]),
                ['note' => 'Rejected after review']
            )
            ->assertOk()
            ->assertJsonPath(
                'refund.status',
                'rejected'
            );

        $this->assertSame(
            'confirmed',
            $this->booking->fresh()->status
        );

        Http::assertNothingSent();
    }

    public function test_api_requires_refund_reason(): void
    {
        $this->actingAs($this->customer)
            ->postJson(
                route('refunds.customer.store', [
                    'id' => $this->booking->id,
                ]),
                []
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason']);

        $this->assertDatabaseCount('refunds', 0);
    }

    public function test_api_requires_rejection_note(): void
    {
        $refund = $this->requestRefund();

        $this->actingAs($this->admin)
            ->postJson(
                route('admin.refunds.reject', [
                    'id' => $refund->id,
                ]),
                []
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['note']);

        $this->assertSame(
            'pending',
            $refund->fresh()->status
        );
    }

    public function test_api_refund_creation_disabled_outside_testing(): void
    {
        $originalEnvironment = app()->environment();

        app()->instance('env', 'local');

        try {
            $this->withSession(['_token' => 'ng33-test-csrf-token'])->actingAs($this->customer)
                ->postJson(
                    route('refunds.customer.store', [
                        'id' => $this->booking->id,
                    ]),
                    [
                        'reason' => 'Disabled request',
                        '_token' => 'ng33-test-csrf-token',
                    ]
                )
                ->assertUnprocessable();

            $this->assertDatabaseCount('refunds', 0);

            Http::assertNothingSent();

        } finally {
            app()->instance(
                'env',
                $originalEnvironment
            );
        }
    }

    public function test_admin_revenue_excludes_successful_refund(): void
    {
        $refund = $this->requestRefund();

        $this->mockRefundGateway();

        $this->service->approveRefund(
            $this->admin,
            $refund->id
        );

        $response = $this->actingAs($this->admin)
            ->getJson(route('admin.dashboard'))
            ->assertOk();

        $this->assertEquals(
            550000,
            $response->json('gross_received')
        );

        $this->assertEquals(
            550000,
            $response->json('total_refunded')
        );

        $this->assertEquals(
            0,
            $response->json('total_revenue')
        );

        $this->assertSame(
            'paid',
            $this->payment->fresh()->status
        );

        $this->getJson(route('admin.payments.index'))
            ->assertOk()
            ->assertJsonPath('data.0.refund.status', 'succeeded');
    }

    public function test_admin_revenue_does_not_deduct_unknown_refund(): void
    {
        $refund = $this->requestRefund();

        $this->mockRefundGateway('unknown', false);

        $this->service->approveRefund(
            $this->admin,
            $refund->id
        );

        $response = $this->actingAs($this->admin)
            ->getJson(route('admin.dashboard'))
            ->assertOk();

        $this->assertEquals(
            550000,
            $response->json('gross_received')
        );

        $this->assertEquals(
            0,
            $response->json('total_refunded')
        );

        $this->assertEquals(
            550000,
            $response->json('total_revenue')
        );
    }
}