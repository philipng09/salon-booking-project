<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Giỏ dịch vụ lưu theo tài khoản (đồng bộ giữa các trình duyệt / thiết bị).
 * Khách chưa đăng nhập vẫn dùng localStorage như cũ (js/cart.js).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cart_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('salon_id')->constrained('salons')->cascadeOnDelete();
            $table->foreignId('service_id')->constrained('services')->cascadeOnDelete();
            // Lịch dự kiến (không bắt buộc) - chỉ để điền sẵn khi đặt lịch
            $table->foreignId('stylist_id')->nullable()->constrained('stylists')->nullOnDelete();
            $table->date('booking_date')->nullable();
            $table->string('start_time', 5)->nullable(); // "HH:MM"
            $table->timestamps();

            // Một dịch vụ chỉ xuất hiện một lần trong giỏ của một người
            $table->unique(['user_id', 'service_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cart_items');
    }
};
