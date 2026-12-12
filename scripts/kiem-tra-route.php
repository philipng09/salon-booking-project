<?php
/**
 * SalonBook - Kiểm tra route trỏ tới Controller/method có thật (Phi).
 * Chạy: php scripts/kiem-tra-route.php   (đứng ở thư mục gốc repo)
 * Không cần php artisan route:list (lệnh đó crash khi có route trỏ tới Controller không tồn tại).
 */
$backend = __DIR__.'/../backend';
require $backend.'/vendor/autoload.php';
$app = require $backend.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$routes = app('router')->getRoutes()->getRoutes();
$broken = [];
$seen = [];
$dups = [];
$ok = 0;
foreach ($routes as $route) {
    $methods = implode('|', array_diff($route->methods(), ['HEAD']));
    $key = $methods.' /'.ltrim($route->uri(), '/');
    if (isset($seen[$key])) {
        $dups[] = $key;
    }
    $seen[$key] = true;

    $action = $route->getActionName();
    if ($action === 'Closure' || str_starts_with($action, 'Illuminate\\') || str_starts_with($action, 'Laravel\\')) {
        $ok++;
        continue;
    }
    [$class, $method] = array_pad(explode('@', $action), 2, '__invoke');
    if (! class_exists($class)) {
        $broken[] = sprintf('%-7s /%-45s -> %s (KHÔNG CÓ CONTROLLER)', $methods, $route->uri(), $class);
    } elseif (! method_exists($class, $method)) {
        $broken[] = sprintf('%-7s /%-45s -> %s@%s (KHÔNG CÓ METHOD)', $methods, $route->uri(), class_basename($class), $method);
    } else {
        $ok++;
    }
}

echo 'Tổng số route: '.count($routes).PHP_EOL;
echo "Route hợp lệ: {$ok}".PHP_EOL;
echo 'Route trỏ tới Controller/method không tồn tại: '.count($broken).PHP_EOL;
foreach ($broken as $line) {
    echo "  ❌ {$line}".PHP_EOL;
}
echo 'Route trùng method + URL: '.count($dups).PHP_EOL;
foreach ($dups as $d) {
    echo "  ❌ {$d}".PHP_EOL;
}
exit($broken || $dups ? 1 : 0);
