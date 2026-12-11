<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;

class RefundDemo
{
    public static function enabled(): bool
    {
        return app()->environment('refund-demo')
            && config('refund.demo_enabled') === true;
    }

    public static function assertSafe(): void
    {
        if (
            !self::enabled()
            || config('database.default') !== 'mysql'
            || config('database.connections.mysql.database')
                !== 'salonbook_ng33_test'
            || filled(config('database.connections.mysql.url'))
            || filled(config('database.connections.mysql.unix_socket'))
            || !in_array(
                config('database.connections.mysql.host'),
                ['127.0.0.1', 'localhost'],
                true
            )
            || config('session.driver') !== 'file'
            || config('cache.default') !== 'array'
        ) {
            throw new RuntimeException(
                'Unsafe Refund Demo configuration.'
            );
        }

        if (
            DB::connection()->getDriverName() !== 'mysql'
            || DB::selectOne('SELECT DATABASE() AS db')->db
                !== 'salonbook_ng33_test'
        ) {
            throw new RuntimeException(
                'Refund Demo requires isolated database.'
            );
        }
    }
}