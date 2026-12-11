<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            // Chống thông báo trùng lặp
            $table->string('event_key', 191)
                ->nullable()
                ->unique();

            // Hỗ trợ truy vấn thông báo chưa đọc
            $table->index(
                [
                    'notifiable_type',
                    'notifiable_id',
                    'read_at'
                ],
                'notifications_unread_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};