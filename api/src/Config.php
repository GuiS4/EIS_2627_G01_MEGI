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

    // Stand-in for the MockGateway (WP1) until the payment module exists. Set CF_DEMO_PAYMENTS=0 to disable.
    public static function demoPaymentsEnabled(): bool {
        $value = getenv('CF_DEMO_PAYMENTS');
        return $value === false || $value === '' || $value === '1';
    }
}
