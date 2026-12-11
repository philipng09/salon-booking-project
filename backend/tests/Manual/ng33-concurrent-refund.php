<?php

use App\Models\Booking;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Salon;
use App\Models\User;
use App\Models\Voucher;
use App\Services\RefundService;
use App\Services\VnpayService;
use App\Services\VnpayRefundService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

$root = $argv[1];

require $root.'/vendor/autoload.php';

$app = require $root.'/bootstrap/app.php';

$app->make(
    \Illuminate\Contracts\Console\Kernel::class
)->bootstrap();

// Never execute against the main database.
if (
    !$app->environment('testing')
    || config('database.default') !== 'mysql'
    || config('database.connections.mysql.database')
        !== 'salonbook_ng33_test'
    || filled(config('database.connections.mysql.url'))
    || !in_array(
        config('database.connections.mysql.host'),
        ['127.0.0.1', 'localhost'],
        true
    )
    || DB::connection()->getDriverName() !== 'mysql'
    || DB::selectOne('SELECT DATABASE() AS db')->db
        !== 'salonbook_ng33_test'
    || config('session.driver') !== 'array'
    || config('cache.default') !== 'array'
) {
    throw new RuntimeException('Unsafe test environment.');
}

Http::preventStrayRequests();

Http::fake(function () {
    throw new RuntimeException('Real HTTP is forbidden.');
});

function check($condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('FAIL: '.$message);
    }

    echo 'PASS: '.$message.PHP_EOL;
}

// =========================================
// WORKER: Independent approval process.
// =========================================

if (($argv[2] ?? '') === 'worker') {

    $worker = $argv[3];
    $refundId = (int) $argv[4];
    $adminId = (int) $argv[5];
    $dir = $argv[6];

    $other = $worker === 'A' ? 'B' : 'A';

    $gateway = new class(
        app(VnpayService::class),
        $dir,
        $worker,
        $other
    ) extends VnpayRefundService {

        public function __construct(
            VnpayService $vnpay,
            private string $dir,
            private string $worker,
            private string $other
        ) {
            parent::__construct($vnpay);
        }

        public function buildRefundRequest(
            Payment $payment,
            string $requestId,
            int $adminId
        ): array {
            return [];
        }

        public function submit(
            Payment $payment,
            string $requestId,
            int $adminId
        ): array {
            if (DB::transactionLevel() !== 0) {
                throw new RuntimeException(
                    'HTTP inside transaction.'
                );
            }

            file_put_contents(
                $this->dir.'/submissions.log',
                $this->worker.PHP_EOL,
                FILE_APPEND | LOCK_EX
            );

            // Hold the simulated gateway response until
            // the other approval process has completed.
            $deadline = microtime(true) + 15;

            while (true) {
                clearstatcache();

                if (is_file(
                    $this->dir.'/'.$this->other.'.done'
                )) {
                    break;
                }

                if (microtime(true) > $deadline) {
                    throw new RuntimeException(
                        'Concurrent worker timed out.'
                    );
                }

                usleep(50000);
            }

            return [
                'status' => 'succeeded',
                'verified' => true,
                'response_code' => '00',
                'gateway_status' => '00',
                'transaction_ref' => '12345679',
            ];
        }
    };

    app()->instance(
        VnpayRefundService::class,
        $gateway
    );

    try {
        $deadline = microtime(true) + 15;

        while (true) {
            clearstatcache();

            if (is_file($dir.'/start')) {
                break;
            }

            if (microtime(true) > $deadline) {
                throw new RuntimeException(
                    'Start barrier timed out.'
                );
            }

            usleep(50000);
        }

        $refund = app(RefundService::class)
            ->approveRefund(
                User::findOrFail($adminId),
                $refundId,
                'Concurrent test '.$worker
            );

        echo json_encode([
            'worker' => $worker,
            'refund_id' => $refund->id,
            'status' => $refund->status,
        ]).PHP_EOL;

    } finally {
        file_put_contents(
            $dir.'/'.$worker.'.done',
            'done'
        );
    }

    exit(0);
}

// =========================================
// PARENT: Create isolated test fixtures.
// =========================================

echo "Database: ".DB::connection()->getDatabaseName().PHP_EOL;

function createUser(string $role): User
{
    return User::create([
        'full_name' => 'NG33 Concurrent '.$role,
        'email' => Str::uuid().'@example.test',
        'password_hash' => Hash::make('test-password'),
        'role' => $role,
        'status' => 'active',
    ]);
}

$owner = createUser('salon_owner');
$customer = createUser('customer');
$adminA = createUser('admin');
$adminB = createUser('admin');

$salon = Salon::create([
    'owner_id' => $owner->id,
    'name' => 'NG33 Concurrent Salon',
    'address' => 'Test Address',
    'status' => 'active',
]);

$voucherId = DB::table('vouchers')->insertGetId([
    'salon_id' => $salon->id,
    'code' => 'NG33'.Str::upper(Str::random(8)),
    'name' => 'Concurrent Refund Voucher',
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

$booking = Booking::create([
    'user_id' => $customer->id,
    'salon_id' => $salon->id,
    'voucher_id' => $voucherId,
    'booking_date' => now('Asia/Ho_Chi_Minh')
        ->addDays(2)->toDateString(),
    'start_time' => '10:00:00',
    'end_time' => '11:00:00',
    'total_price' => 550000,
    'status' => 'confirmed',
    'expires_at' => null,
]);

do {
    $orderCode = random_int(100000, 999999999);
} while (
    Payment::where('order_code', $orderCode)->exists()
);

$payment = Payment::create([
    'booking_id' => $booking->id,
    'method' => 'vnpay',
    'payment_method' => 'vnpay',
    'amount' => 550000,
    'status' => 'paid',
    'order_code' => $orderCode,
    'transaction_ref' => '12345678',
    'checkout_url' => 'https://example.test/payment',
    'paid_at' => now(),
]);

$refund = app(RefundService::class)->requestRefund(
    $customer,
    $booking->id,
    'Concurrent approval test'
);

$dir = sys_get_temp_dir().'/ng33-'.bin2hex(random_bytes(8));

if (!mkdir($dir, 0700)) {
    throw new RuntimeException('Cannot create test directory.');
}

$workers = [];

try {
    foreach ([
        'A' => $adminA->id,
        'B' => $adminB->id,
    ] as $name => $adminId) {

        $process = new Process([
            PHP_BINARY,
            __FILE__,
            $root,
            'worker',
            $name,
            (string) $refund->id,
            (string) $adminId,
            $dir,
        ], $root);

        $process->setTimeout(45);
        $process->start();

        $workers[$name] = $process;
    }

    file_put_contents($dir.'/start', 'start');

    foreach ($workers as $name => $process) {
        $process->wait();

        echo "Worker ".$name.": ".
            $process->getOutput();

        if (!$process->isSuccessful()) {
            throw new RuntimeException(
                $process->getErrorOutput()
            );
        }
    }

    $submissions = is_file($dir.'/submissions.log')
        ? file(
            $dir.'/submissions.log',
            FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES
        )
        : [];

    $refund->refresh();
    $booking->refresh();
    $payment->refresh();

    check(
        count($submissions) === 1,
        'Gateway submitted exactly once'
    );

    check(
        Refund::where('payment_id', $payment->id)
            ->count() === 1,
        'Exactly one refund record'
    );

    check(
        $refund->status === 'succeeded',
        'Final refund succeeded'
    );

    check(
        $booking->status === 'cancelled',
        'Booking cancelled'
    );

    check(
        $payment->status === 'paid',
        'Original payment preserved'
    );

    check(
        (int) Voucher::findOrFail($voucherId)
            ->used_count === 2,
        'Voucher released exactly once'
    );

    check(
        in_array(
            (int) $refund->approved_by,
            [$adminA->id, $adminB->id],
            true
        ),
        'Valid approving administrator'
    );

    check(
        $refund->request_id !== null
        && $refund->refunded_at !== null,
        'Refund audit data preserved'
    );

    echo PHP_EOL."NG33 CONCURRENT REFUND: PASS".PHP_EOL;

} finally {
    foreach ($workers as $process) {
        if ($process->isRunning()) {
            $process->stop(1);
        }
    }
}