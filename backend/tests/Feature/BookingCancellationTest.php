<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Payment;
use App\Models\Salon;
use App\Models\User;
use App\Models\Voucher;
use App\Services\PaymentReconciliationService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class BookingCancellationTest extends TestCase
{
    private User $customer;
    private Booking $booking;
    private Voucher $voucher;

    protected function setUp(): void
    {
        parent::setUp();

        // NG28 SAFETY: Chi su dung SQLite in-memory.
        if (
            !app()->environment('testing')
            || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:'
            || filled(config('database.connections.sqlite.url'))
            || config('session.driver') !== 'array'
            || config('cache.default') !== 'array'
        ) {
            throw new RuntimeException(
                'NG28 chi duoc chay tren SQLite in-memory.'
            );
        }

        if (
            DB::connection()->getDriverName() !== 'sqlite'
            || DB::connection()->getDatabaseName() !== ':memory:'
        ) {
            throw new RuntimeException(
                'Database test khong an toan.'
            );
        }

        Http::preventStrayRequests();

        $this->assertSame(
            0,
            Artisan::call('migrate', [
                '--force' => true,
            ])
        );

        config([
            'vnpay.reconcile_enabled' => false,
            'vnpay.timezone' => 'Asia/Ho_Chi_Minh',
        ]);

        $this->createTestData();
    }

    private function createUser(string $role): User
    {
        return User::create([
            'full_name' => 'NG28 Test User',
            'email' => Str::uuid().'@example.test',
            'password_hash' => Hash::make('test-password'),
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function createTestData(): void
    {
        $owner = $this->createUser('salon_owner');

        $this->customer = $this->createUser('customer');

        $salon = Salon::create([
            'owner_id' => $owner->id,
            'name' => 'NG28 Test Salon',
            'address' => 'Test Address',
            'status' => 'active',
        ]);

        $voucherId = DB::table('vouchers')->insertGetId([
            'salon_id' => $salon->id,
            'code' => 'NG28TEST',
            'name' => 'NG28 Test Voucher',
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

        $this->voucher = Voucher::findOrFail($voucherId);

        $this->booking = Booking::create([
            'user_id' => $this->customer->id,
            'salon_id' => $salon->id,
            'voucher_id' => $this->voucher->id,
            'booking_date' => now('Asia/Ho_Chi_Minh')
                ->addDays(2)->toDateString(),
            'start_time' => '10:00:00',
            'end_time' => '11:00:00',
            'total_price' => 550000,
            'status' => 'pending',
            'expires_at' => now()->addMinutes(30),
        ]);
    }

    private function createPayment(
        string $method,
        string $status,
        array $overrides = []
    ): Payment {
        return Payment::create(array_replace([
            'booking_id' => $this->booking->id,
            'method' => $method,
            'payment_method' => $method,
            'amount' => 550000,
            'status' => $status,
            'expires_at' => $method === 'vnpay'
                ? now()->addMinutes(30)
                : null,
            'paid_at' => $status === 'paid'
                ? now()
                : null,
        ], $overrides));
    }

    private function cancelBooking(?User $user = null)
    {
        return $this->actingAs(
            $user ?? $this->customer
        )->postJson(
            route('bookings.cancel', [
                'id' => $this->booking->id,
            ])
        );
    }

    private function assertCancelled(): void
    {
        $this->assertSame(
            'cancelled',
            $this->booking->fresh()->status
        );

        $this->assertNull(
            $this->booking->fresh()->expires_at
        );

        $this->assertEquals(
            2,
            $this->voucher->fresh()->used_count
        );
    }

    private function assertPending(): void
    {
        $this->assertSame(
            'pending',
            $this->booking->fresh()->status
        );

        $this->assertEquals(
            3,
            $this->voucher->fresh()->used_count
        );
    }

    // TC01: Booking chua co Payment.
    public function test_booking_without_payment_can_be_cancelled(): void
    {
        $this->cancelBooking()->assertOk();

        $this->assertCancelled();
    }

    // TC02: Huy lich tien mat chua thu.
    public function test_pending_cash_payment_can_be_cancelled(): void
    {
        $payment = $this->createPayment('cash', 'pending');

        $this->cancelBooking()->assertOk();

        $this->assertCancelled();

        $this->assertSame(
            'cancelled',
            $payment->fresh()->status
        );

        $this->assertNull(
            $payment->fresh()->expires_at
        );
    }

    // TC03: VNPAY failed.
    public function test_failed_vnpay_booking_can_be_cancelled(): void
    {
        $payment = $this->createPayment('vnpay', 'failed');

        $this->cancelBooking()->assertOk();

        $this->assertCancelled();

        $this->assertSame('failed', $payment->fresh()->status);
    }

    // TC04: VNPAY cancelled.
    public function test_cancelled_vnpay_payment_is_preserved(): void
    {
        $payment = $this->createPayment('vnpay', 'cancelled');

        $this->cancelBooking()->assertOk();

        $this->assertCancelled();

        $this->assertSame(
            'cancelled',
            $payment->fresh()->status
        );
    }

    // TC05: VNPAY expired.
    public function test_expired_vnpay_booking_can_be_cancelled(): void
    {
        $payment = $this->createPayment('vnpay', 'expired');

        $this->cancelBooking()->assertOk();

        $this->assertCancelled();

        $this->assertSame('expired', $payment->fresh()->status);
    }

    // TC06: VNPAY pending phai doi soat.
    public function test_pending_vnpay_payment_blocks_cancellation(): void
    {
        $payment = $this->createPayment('vnpay', 'pending');

        $this->cancelBooking()->assertStatus(422);

        $this->assertPending();

        $this->assertSame('pending', $payment->fresh()->status);
    }

    // TC07: VNPAY paid chua duoc hoan tien.
    public function test_paid_vnpay_payment_blocks_direct_cancellation(): void
    {
        $this->booking->update([
            'status' => 'confirmed',
            'expires_at' => null,
        ]);

        $payment = $this->createPayment('vnpay', 'paid');

        $this->cancelBooking()->assertStatus(422);

        $this->assertSame(
            'confirmed',
            $this->booking->fresh()->status
        );

        $this->assertSame('paid', $payment->fresh()->status);

        $this->assertEquals(
            3,
            $this->voucher->fresh()->used_count
        );
    }

    // TC08: Booking completed.
    public function test_completed_booking_cannot_be_cancelled(): void
    {
        $this->booking->update(['status' => 'completed']);

        $this->cancelBooking()->assertStatus(422);

        $this->assertSame(
            'completed',
            $this->booking->fresh()->status
        );

        $this->assertEquals(
            3,
            $this->voucher->fresh()->used_count
        );
    }

    // TC09: Booking da huy.
    public function test_cancelled_booking_cannot_be_cancelled_again(): void
    {
        $this->booking->update(['status' => 'cancelled']);

        $this->cancelBooking()->assertStatus(422);

        $this->assertEquals(
            3,
            $this->voucher->fresh()->used_count
        );
    }

    // TC10: Con duoi 2 gio den lich hen.
    public function test_booking_within_two_hours_cannot_be_cancelled(): void
    {
        $time = now('Asia/Ho_Chi_Minh')->addHour();

        $this->booking->update([
            'booking_date' => $time->toDateString(),
            'start_time' => $time->format('H:i:s'),
            'end_time' => $time->copy()->addMinutes(30)
                ->format('H:i:s'),
        ]);

        $this->cancelBooking()->assertStatus(422);

        $this->assertPending();
    }

    // TC11: Khong duoc huy booking cua nguoi khac.
    public function test_customer_cannot_cancel_another_customers_booking(): void
    {
        $otherCustomer = $this->createUser('customer');

        $this->cancelBooking($otherCustomer)->assertNotFound();

        $this->assertPending();
    }

    // TC12: Hoan voucher dung mot luot.
    public function test_cancellation_releases_one_voucher_usage(): void
    {
        $this->cancelBooking()->assertOk();

        $this->assertCancelled();
    }

    // TC13: Chong hoan voucher hai lan.
    public function test_repeated_cancellation_does_not_release_voucher_twice(): void
    {
        $this->cancelBooking()->assertOk();

        $this->cancelBooking()->assertStatus(422);

        $this->assertCancelled();
    }

    // TC14: Co nhieu Payment, mot Payment da paid.
    public function test_paid_payment_blocks_all_cancellation_changes(): void
    {
        $cash = $this->createPayment('cash', 'pending');

        $vnpay = $this->createPayment('vnpay', 'paid');

        $this->cancelBooking()->assertStatus(422);

        $this->assertPending();

        $this->assertSame('pending', $cash->fresh()->status);

        $this->assertSame('paid', $vnpay->fresh()->status);
    }

    // TC15: Gateway bao da nhan tien sau khi huy lich.
    public function test_late_success_does_not_restore_cancelled_booking(): void
    {
        $payment = $this->createPayment('vnpay', 'expired');

        $this->cancelBooking()->assertOk();

        $result = DB::transaction(function () use ($payment) {
            $booking = Booking::lockForUpdate()
                ->findOrFail($this->booking->id);

            $lockedPayment = Payment::lockForUpdate()
                ->findOrFail($payment->id);

            return app(PaymentReconciliationService::class)
                ->handleSuccess(
                    $booking,
                    $lockedPayment,
                    [
                        'vnp_TransactionNo' => '123456789',
                        'vnp_PayDate' => now('Asia/Ho_Chi_Minh')
                            ->format('YmdHis'),
                    ]
                );
        });

        $this->assertSame('paid_manual_review', $result);

        $this->assertCancelled();

        $this->assertSame('paid', $payment->fresh()->status);
    }

    // TC16: Xoa thoi han giu cho sau khi huy.
    public function test_cancellation_clears_booking_hold(): void
    {
        $this->assertTrue(
            $this->booking->isHoldingSlot()
        );

        $this->cancelBooking()->assertOk();

        $this->assertFalse(
            $this->booking->fresh()->isHoldingSlot()
        );

        $this->assertCancelled();
    }

    // TC17: Trang thai khong xac dinh phai bi chan.
    public function test_unknown_payment_status_blocks_cancellation(): void
    {
        $payment = $this->createPayment('vnpay', 'unknown');

        $this->cancelBooking()->assertStatus(422);

        $this->assertPending();

        $this->assertSame(
            'unknown',
            $payment->fresh()->status
        );
    }
}
