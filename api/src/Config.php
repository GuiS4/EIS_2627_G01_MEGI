<?php
declare(strict_types=1);
namespace CourierFlow;

// Central place for logistics settings. Each value can be overridden with an environment variable.
final class Config {
    // Seconds a courier has to accept or decline a dispatch proposal (WP3).
    public static function proposalSeconds(): int {
        return (int)(getenv('CF_PROPOSAL_SECONDS') ?: 60);
    }

    // Minutes during which a courier who declined (or let expire) an order is not asked again for it.
    public static function declineCooldownMinutes(): int {
        return (int)(getenv('CF_DECLINE_COOLDOWN_MIN') ?: 10);
    }

    // OSRM server used for road distances and route geometry. Set CF_OSRM_URL=off to always use straight lines.
    public static function osrmUrl(): string {
        return rtrim(getenv('CF_OSRM_URL') ?: 'https://router.project-osrm.org', '/');
    }

    // Demo shortcut that marks orders as paid WITHOUT MockGateway. Since the real payment module (WP1)
    // exists it is OFF for the website and only stays on for the automated CLI tests.
    // Force it with CF_DEMO_PAYMENTS=1 (on) or CF_DEMO_PAYMENTS=0 (off).
    public static function demoPaymentsEnabled(): bool {
        $value = getenv('CF_DEMO_PAYMENTS');
        if ($value !== false && $value !== '') return $value === '1';
        return PHP_SAPI === 'cli';
    }

    // ---- Per-developer settings from api/config.local.php (ignored by git, see api/config.example.php) ----

    private static ?array $local = null;

    public static function local(string $key, mixed $default = null): mixed {
        if (self::$local === null) {
            $file = __DIR__ . '/../config.local.php';
            self::$local = is_file($file) ? (array)(require $file) : [];
        }
        return self::$local[$key] ?? $default;
    }

    // ---- WP1 payments (MockGateway) ----
    // The team's MockGateway sandbox. It is only a TEST key for a payment simulator (no real money),
    // so it is kept here on purpose: payments work for everyone right after cloning the repository.
    // A different gateway can be set in api/config.local.php or with CF_MOCKGATEWAY_SLUG / CF_MOCKGATEWAY_KEY.
    private const MOCKGATEWAY_SLUG = 'stripe-abkag9';
    private const MOCKGATEWAY_TEST_KEY = 'sk_test_AH307tGjz6EITgCwnUBmth9wROfyg6kKRUVKK7pXClKlEufk5CJrci6po8yx9NPfZfbbFl14c6MUgMdZi44EjyBG8Ja8vxDzBG5';

    public static function mockGatewaySlug(): string {
        return (string)(getenv('CF_MOCKGATEWAY_SLUG') ?: self::local('mockgateway_slug', self::MOCKGATEWAY_SLUG));
    }

    public static function mockGatewayKey(): string {
        return (string)(getenv('CF_MOCKGATEWAY_KEY') ?: self::local('mockgateway_key', self::MOCKGATEWAY_TEST_KEY));
    }

    // 'mockgateway' (normal) or 'simulation' (offline fallback for the live demo, see payment-simulator.html)
    public static function paymentMode(): string {
        return (getenv('CF_PAYMENT_MODE') ?: self::local('payment_mode', 'mockgateway')) === 'simulation' ? 'simulation' : 'mockgateway';
    }
}
