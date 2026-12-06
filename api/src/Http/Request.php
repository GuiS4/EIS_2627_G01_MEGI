<?php
declare(strict_types=1);
namespace CourierFlow\Http;

use CourierFlow\Support\LogisticsException;

final class Request {
    private ?array $json = null;

    public function __construct(public readonly string $method, public readonly string $path, public array $params = []) {}

    public static function fromGlobals(): self {
        $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        // Keep only what comes after "/api", so it works in any XAMPP sub-folder (e.g. /EIS_2627_G01_MEGI/api/routes).
        $pos = strpos($uri, '/api/');
        $path = $pos === false ? '/' : substr($uri, $pos + 4);
        return new self(strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'), '/' . trim($path, '/'));
    }

    /** JSON body as an array. */
    public function body(): array {
        if ($this->json === null) {
            $raw = file_get_contents('php://input') ?: '';
            if ($raw === '') return $this->json = [];
            $data = json_decode($raw, true);
            if (!is_array($data)) throw LogisticsException::invalid('Request body must be valid JSON');
            $this->json = $data;
        }
        return $this->json;
    }

    public function int(string $param): int {
        return (int)$this->params[$param];
    }

    public function query(string $key, ?string $default = null): ?string {
        $val = $_GET[$key] ?? null;
        return is_string($val) && trim($val) !== '' ? trim($val) : $default;
    }
}
