<?php
declare(strict_types=1);
namespace CourierFlow;
use PDO;

final class Database {
    public static function connection(): PDO {
        // Environment variables first, then api/config.local.php (per developer, ignored by git), then XAMPP defaults.
        $host = getenv('DB_HOST') ?: Config::local('host', '127.0.0.1');
        $port = getenv('DB_PORT') ?: Config::local('port', '3306');
        $name = getenv('DB_NAME') ?: Config::local('name', 'courierflow');
        $user = getenv('DB_USER') ?: Config::local('user', 'root');
        $pass = getenv('DB_PASSWORD') ?: Config::local('password', '');
        $dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";
        return new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
}
