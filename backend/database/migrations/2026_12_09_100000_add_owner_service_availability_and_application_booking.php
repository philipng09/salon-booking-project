<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * MY06 - Ngừng cung cấp dịch vụ thay vì xóa vật lý.
     * MY16 - Liên kết hồ sơ ứng viên với lịch hẹn đã tạo.
     * Chỉ thêm cột nếu chưa tồn tại, không đụng dữ liệu cũ.
     */
    public function up(): void
    {
        if (!Schema::hasColumn('services', 'is_active')) {
            Schema::table('services', function (Blueprint $table) {
                $table->boolean('is_active')->default(true);
            });
        }

        if (!Schema::hasColumn('hair_model_applications', 'booking_id')) {
            Schema::table('hair_model_applications', function (Blueprint $table) {
                $table->foreignId('booking_id')
                    ->nullable()
                    ->constrained('bookings')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('hair_model_applications', 'booking_id')) {
            Schema::table('hair_model_applications', function (Blueprint $table) {
                $table->dropConstrainedForeignId('booking_id');
            });
        }

        if (Schema::hasColumn('services', 'is_active')) {
            Schema::table('services', function (Blueprint $table) {
                $table->dropColumn('is_active');
            });
        }
    }
};
