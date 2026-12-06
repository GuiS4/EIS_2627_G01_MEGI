<?php
declare(strict_types=1);
namespace CourierFlow\Geo;

use CourierFlow\Support\LogisticsException;

final class Geo {
    private const EARTH_RADIUS_KM = 6371.0;

    // Great-circle ("as the crow flies") distance between two GPS points, in km (Haversine formula).
    public static function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        return 2 * self::EARTH_RADIUS_KM * asin(min(1.0, sqrt($a)));
    }

    public static function assertCoordinates(mixed $lat, mixed $lng, string $label): array {
        if (!is_numeric($lat) || !is_numeric($lng)) throw LogisticsException::invalid("$label coordinates are required");
        $lat = (float)$lat; $lng = (float)$lng;
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) throw LogisticsException::invalid("$label coordinates are out of range");
        return [$lat, $lng];
    }
}
