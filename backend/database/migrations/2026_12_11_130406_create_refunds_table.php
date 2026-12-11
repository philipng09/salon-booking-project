<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('refunds', function (Blueprint $table) {
            $table->id();

            $table->foreignId('payment_id')
                ->unique()
                ->constrained('payments')
                ->restrictOnDelete();

            $table->foreignId('requested_by')
                ->constrained('users')
                ->restrictOnDelete();

            $table->foreignId('approved_by')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();

            $table->decimal('amount', 12, 2);
            $table->text('reason');

            $table->string('status', 20)
                ->default('pending');

            $table->string('request_id', 32)
                ->nullable()
                ->unique();

            $table->string('transaction_ref', 100)
                ->nullable();

            $table->string('response_code', 10)
                ->nullable();

            $table->string('gateway_status', 10)
                ->nullable();

            $table->text('admin_note')->nullable();

            $table->dateTime('requested_at');
            $table->dateTime('approved_at')->nullable();
            $table->dateTime('submitted_at')->nullable();
            $table->dateTime('refunded_at')->nullable();

            $table->timestamps();

            $table->index(['status', 'requested_at']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('refunds')
            && \Illuminate\Support\Facades\DB::table('refunds')->exists()) {
            throw new \RuntimeException(
                'Cannot drop refund financial records.'
            );
        }

        Schema::dropIfExists('refunds');
    }
};