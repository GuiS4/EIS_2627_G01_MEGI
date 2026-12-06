<?php
declare(strict_types=1);
namespace CourierFlow\Geo;

interface RoutingProvider {
    /**
     * Road route through the points in the given order.
     * @param array<int, array{0: float, 1: float}> $points list of [lat, lng]
     * @return array{distance_km: float, duration_min: ?float, geometry: array<int, array{0: float, 1: float}>, source: string}
     */
    public function route(array $points): array;
}
