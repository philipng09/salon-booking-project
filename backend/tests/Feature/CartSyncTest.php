<?php

namespace Tests\Feature;

use App\Models\Salon;
use App\Models\Service;
use App\Models\Stylist;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Giỏ dịch vụ lưu DB: cùng tài khoản -> cùng giỏ trên mọi trình duyệt.
 * Chạy trên SQLite in-memory (phpunit.xml).
 */
class CartSyncTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;
    private Salon $salon;
    private Service $service;
    private Service $service2;
    private Stylist $stylist;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        $owner = $this->makeUser('salon_owner');
        $this->customer = $this->makeUser('customer');

        $this->salon = Salon::create([
            'owner_id' => $owner->id,
            'name' => 'Cart Test Salon',
            'address' => 'Test Address',
            'status' => 'active',
        ]);

        $this->service = Service::create([
            'salon_id' => $this->salon->id, 'category' => 'cut', 'name' => 'Cắt tóc',
            'price' => 100000, 'duration' => 30, 'is_active' => true,
        ]);
        $this->service2 = Service::create([
            'salon_id' => $this->salon->id, 'category' => 'color', 'name' => 'Nhuộm',
            'price' => 300000, 'duration' => 60, 'is_active' => true,
        ]);
        $this->stylist = Stylist::create([
            'salon_id' => $this->salon->id, 'name' => 'Stylist A',
        ]);
    }

    private function makeUser(string $role): User
    {
        return User::create([
            'full_name' => 'Cart Test',
            'email' => Str::uuid().'@example.test',
            'password_hash' => Hash::make('test-password'),
            'role' => $role,
            'status' => 'active',
        ]);
    }

    public function test_guest_cannot_access_cart(): void
    {
        $this->getJson('/cart-items')->assertStatus(401);
        $this->putJson('/cart-items', ['items' => []])->assertStatus(401);
    }

    public function test_non_customer_is_forbidden(): void
    {
        $this->actingAs($this->makeUser('salon_owner'))
            ->getJson('/cart-items')->assertStatus(403);
    }

    public function test_customer_sync_then_read_back(): void
    {
        $this->actingAs($this->customer)->putJson('/cart-items', ['items' => [
            ['salonId' => $this->salon->id, 'serviceId' => (string) $this->service->id,
             'stylistId' => (string) $this->stylist->id, 'date' => '2026-12-20', 'time' => '10:30'],
            ['salonId' => $this->salon->id, 'serviceId' => $this->service2->id],
        ]])->assertOk()->assertJsonCount(2, 'items');

        // "Trình duyệt khác" của cùng tài khoản đọc lại đúng giỏ
        $this->actingAs($this->customer)->getJson('/cart-items')
            ->assertOk()
            ->assertExactJson(['items' => [
                ['salonId' => $this->salon->id, 'serviceId' => (string) $this->service->id,
                 'stylistId' => (string) $this->stylist->id, 'date' => '2026-12-20', 'time' => '10:30'],
                ['salonId' => $this->salon->id, 'serviceId' => (string) $this->service2->id],
            ]]);

        // Ghi đè: xóa bớt 1 dịch vụ
        $this->actingAs($this->customer)->putJson('/cart-items', ['items' => [
            ['salonId' => $this->salon->id, 'serviceId' => $this->service2->id],
        ]])->assertOk()->assertJsonCount(1, 'items');

        $this->assertDatabaseCount('cart_items', 1);
    }

    public function test_carts_are_isolated_between_users(): void
    {
        $this->actingAs($this->customer)->putJson('/cart-items', ['items' => [
            ['salonId' => $this->salon->id, 'serviceId' => $this->service->id],
        ]])->assertOk();

        $this->actingAs($this->makeUser('customer'))->getJson('/cart-items')
            ->assertOk()->assertExactJson(['items' => []]);
    }

    public function test_invalid_items_are_dropped(): void
    {
        $other = Salon::create([
            'owner_id' => $this->salon->owner_id, 'name' => 'Other', 'address' => 'X', 'status' => 'active',
        ]);
        $otherStylist = Stylist::create(['salon_id' => $other->id, 'name' => 'B']);
        $inactive = Service::create([
            'salon_id' => $this->salon->id, 'category' => 'x', 'name' => 'Ngừng bán',
            'price' => 1, 'duration' => 10, 'is_active' => false,
        ]);

        $this->actingAs($this->customer)->putJson('/cart-items', ['items' => [
            ['salonId' => $other->id, 'serviceId' => $this->service->id],      // sai salon
            ['salonId' => $this->salon->id, 'serviceId' => $inactive->id],     // ngừng bán
            ['salonId' => $this->salon->id, 'serviceId' => 999999],            // không tồn tại
            ['salonId' => $this->salon->id, 'serviceId' => $this->service2->id, // chuyên viên salon khác -> bỏ lịch
             'stylistId' => $otherStylist->id, 'date' => '2026-12-20', 'time' => '09:00'],
        ]])->assertOk()->assertExactJson(['items' => [
            ['salonId' => $this->salon->id, 'serviceId' => (string) $this->service2->id],
        ]]);
    }

    public function test_bad_payload_returns_422(): void
    {
        $this->actingAs($this->customer)
            ->putJson('/cart-items', ['items' => [['salonId' => 'abc']]])
            ->assertStatus(422);
    }
}
