<?php
declare(strict_types=1);
namespace CourierFlow\Support;

use RuntimeException;

// A business-rule failure with the HTTP status the API should answer with (400, 403, 404, 409, 422...).
class LogisticsException extends RuntimeException {
    public function __construct(string $message, private int $status = 422, private array $details = []) {
        parent::__construct($message);
    }
    public function status(): int { return $this->status; }
    public function details(): array { return $this->details; }

    public static function notFound(string $what): self { return new self("$what not found", 404); }
    public static function forbidden(string $message = 'You are not allowed to do this'): self { return new self($message, 403); }
    public static function conflict(string $message, array $details = []): self { return new self($message, 409, $details); }
    public static function invalid(string $message, array $details = []): self { return new self($message, 422, $details); }
}
