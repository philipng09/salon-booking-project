<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Salon;
use App\Models\Service;
use App\Models\Stylist;
use App\Models\User;
use App\Models\Voucher;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class BookingSupportAvailabilityTest extends TestCase
{
    private User $customer;
    private Salon $salon;
    private Service $service;
    private Stylist $stylist;
    private string $bookingDate;

    protected function setUp(): void
    {
        parent::setUp();

        // Chỉ sử dụng SQLite in-memory cho test tích hợp.
        if (
            !app()->environment('testing')
            || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:'
            || filled(config('database.connections.sqlite.url'))
            || config('session.driver') !== 'array'
            || config('cache.default') !== 'array'
        ) {
            throw new RuntimeException(
                'BookingSupportAvailabilityTest chỉ được chạy trên SQLite in-memory.'
            );
        }

        if (
            DB::connection()->getDriverName() !== 'sqlite'
            || DB::connection()->getDatabaseName() !== ':memory:'
        ) {
            throw new RuntimeException('Database test không an toàn.');
        }

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
        $this->createTestData();
    }

    private function createUser(string $role): User
    {
        return User::create([
            'full_name' => 'Booking Support Test User',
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

        $this->salon = Salon::create([
            'owner_id' => $owner->id,
            'name' => 'Availability Test Salon',
            'address' => 'Test Address',
            'opening_hours' => '08:00 - 20:00',
            'status' => 'active',
        ]);

        $this->service = Service::create([
            'salon_id' => $this->salon->id,
            'name' => 'Test service',
            'price' => 250000,
            'duration' => 60,
            'description' => 'Service for availability tests',
            'is_active' => true,
        ]);

        $this->stylist = Stylist::create([
            'salon_id' => $this->salon->id,
            'name' => 'Test stylist',
            'available_hours' => [
                '09:00', '09:30', '10:00', '10:30',
                '11:00', '11:30', '12:00',
            ],
        ]);

        $this->bookingDate = now('Asia/Ho_Chi_Minh')
            ->addDays(3)
            ->toDateString();
    }

    private function availabilityUrl(): string
    {
        return '/booking/available-slots?'.http_build_query([
            'salon_id' => $this->salon->id,
            'stylist_id' => $this->stylist->id,
            'date' => $this->bookingDate,
            'service_ids' => $this->service->id,
        ]);
    }

    public function test_guest_can_view_available_slots_without_a_customer_session(): void
    {
        $response = $this->getJson($this->availabilityUrl());

        $response
            ->assertOk()
            ->assertJsonPath('salon_id', $this->salon->id)
            ->assertJsonPath('stylist_id', $this->stylist->id);

        $times = collect($response->json('available_slots'))
            ->pluck('start_time')
            ->all();

        $this->assertContains('09:00', $times);
        $this->assertContains('10:00', $times);
    }

    public function test_booked_stylist_interval_is_removed_from_guest_availability(): void
    {
        Booking::create([
            'user_id' => $this->customer->id,
            'salon_id' => $this->salon->id,
            'stylist_id' => $this->stylist->id,
            'booking_date' => $this->bookingDate,
            'start_time' => '10:00:00',
            'end_time' => '11:00:00',
            'total_price' => 250000,
            'status' => 'pending',
            'expires_at' => now()->addMinutes(30),
        ]);

        $response = $this->getJson($this->availabilityUrl())->assertOk();
        $times = collect($response->json('available_slots'))
            ->pluck('start_time')
            ->all();

        // The 60-minute service cannot overlap 10:00–11:00, including 09:30.
        $this->assertNotContains('09:30', $times);
        $this->assertNotContains('10:00', $times);
        $this->assertNotContains('10:30', $times);
        $this->assertContains('09:00', $times);
        $this->assertContains('11:00', $times);
    }

    public function test_cancelled_booking_releases_the_stylist_slot(): void
    {
        $booking = Booking::create([
            'user_id' => $this->customer->id,
            'salon_id' => $this->salon->id,
            'stylist_id' => $this->stylist->id,
            'booking_date' => $this->bookingDate,
            'start_time' => '10:00:00',
            'end_time' => '11:00:00',
            'total_price' => 250000,
            'status' => 'cancelled',
            'expires_at' => null,
        ]);

        $response = $this->getJson($this->availabilityUrl())->assertOk();
        $times = collect($response->json('available_slots'))
            ->pluck('start_time')
            ->all();

        $this->assertNotNull($booking->id);
        $this->assertContains('10:00', $times);
    }

    public function test_customer_sees_current_vouchers_for_the_selected_salon(): void
    {
        Voucher::create([
            'salon_id' => $this->salon->id,
            'code' => 'SALON10',
            'name' => 'Salon discount',
            'discount_type' => 'percent',
            'discount_value' => 10,
            'max_discount' => 50000,
            'min_order_value' => 200000,
            'usage_limit' => 10,
            'used_count' => 0,
            'starts_at' => now()->subDay(),
            'expires_at' => now()->addDays(5),
            'status' => 'active',
        ]);

        Voucher::create([
            'salon_id' => null,
            'code' => 'GLOBAL50',
            'name' => 'Platform discount',
            'discount_type' => 'fixed',
            'discount_value' => 50000,
            'min_order_value' => 500000,
            'usage_limit' => 10,
            'used_count' => 0,
            'starts_at' => now()->subDay(),
            'expires_at' => now()->addDays(3),
            'status' => 'active',
        ]);

        Voucher::create([
            'salon_id' => $this->salon->id,
            'code' => 'EXPIRED',
            'name' => 'Expired voucher',
            'discount_type' => 'fixed',
            'discount_value' => 10000,
            'min_order_value' => 0,
            'usage_limit' => 10,
            'used_count' => 0,
            'starts_at' => now()->subDays(3),
            'expires_at' => now()->subMinute(),
            'status' => 'active',
        ]);

        $response = $this->actingAs($this->customer)
            ->getJson('/booking/available-vouchers?'.http_build_query([
                'salon_id' => $this->salon->id,
                'service_ids' => $this->service->id,
            ]))
            ->assertOk();

        $vouchers = collect($response->json('available_vouchers'))
            ->keyBy('code');

        $this->assertCount(2, $vouchers);
        $this->assertTrue($vouchers['SALON10']['can_apply']);
        $this->assertSame(25000.0, (float) $vouchers['SALON10']['discount_amount']);
        $this->assertFalse($vouchers['GLOBAL50']['can_apply']);
        $this->assertNotNull($vouchers['GLOBAL50']['reason']);
        $this->assertArrayNotHasKey('EXPIRED', $vouchers->all());
    }
}
