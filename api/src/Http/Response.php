<?php
declare(strict_types=1);
namespace CourierFlow\Http;

final class Response {
    public static function json(mixed $data, int $status = 200): void {
        ini_set('serialize_precision', '-1'); // 0.01 stays 0.01 in JSON (XAMPP defaults to 17 digits)
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    public static function error(string $message, int $status, array $details = []): void {
        self::json(['error' => $message] + ($details ? ['details' => $details] : []), $status);
    }
}
