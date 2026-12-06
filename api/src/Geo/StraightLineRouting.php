<?php
declare(strict_types=1);
namespace CourierFlow\Geo;

// Fallback used when OSRM cannot be reached: straight lines between the points.
final class StraightLineRouting implements RoutingProvider {
    public function route(array $points): array {
        $distance = 0.0;
        for ($i = 1; $i < count($points); $i++) {
            $distance += Geo::haversineKm($points[$i - 1][0], $points[$i - 1][1], $points[$i][0], $points[$i][1]);
        }
        return ['distance_km' => round($distance, 3), 'duration_min' => null, 'geometry' => array_values($points), 'source' => 'straight-line'];
    }
}
