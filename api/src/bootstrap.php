<?php
declare(strict_types=1);

// Simple PSR-4 style autoloader: CourierFlow\Services\RouteService -> src/Services/RouteService.php
spl_autoload_register(static function (string $class): void {
    $prefix = 'CourierFlow\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) return;
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) require_once $file;
});
