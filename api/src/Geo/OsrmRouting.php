<?php
declare(strict_types=1);
namespace CourierFlow\Geo;

use Throwable;

// Asks the OSRM (Open Source Routing Machine) API for the real road route through all points.
// Example call: GET {server}/route/v1/driving/-8.598,41.178;-8.61,41.15?overview=full&geometries=geojson
// If the server is down or slow, it falls back to straight-line distances so the app keeps working.
final class OsrmRouting implements RoutingProvider {
    public function __construct(private string $baseUrl, private RoutingProvider $fallback = new StraightLineRouting(), private int $timeoutSeconds = 6) {}

    public function route(array $points): array {
        if (count($points) < 2) return $this->fallback->route($points);
        if ($this->baseUrl === 'off') return $this->fallback->route($points);
        try {
            // OSRM expects "lng,lat" pairs separated by ";".
            $coords = implode(';', array_map(fn($p) => sprintf('%.6F,%.6F', $p[1], $p[0]), $points));
            $url = $this->baseUrl . '/route/v1/driving/' . $coords . '?overview=full&geometries=geojson';
            $json = $this->httpGet($url);
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            if (($data['code'] ?? '') !== 'Ok' || empty($data['routes'][0])) return $this->fallback->route($points);
            $route = $data['routes'][0];
            // GeoJSON is [lng, lat]; Leaflet wants [lat, lng].
            $geometry = array_map(fn($c) => [(float)$c[1], (float)$c[0]], $route['geometry']['coordinates'] ?? []);
            return [
                'distance_km' => round(((float)$route['distance']) / 1000, 3),
                'duration_min' => round(((float)$route['duration']) / 60, 1),
                'geometry' => $geometry,
                'source' => 'osrm',
            ];
        } catch (Throwable) {
            return $this->fallback->route($points);
        }
    }

    private function httpGet(string $url): string {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_USERAGENT => 'CourierFlow-EIS/1.0',
        ]);
        $body = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        if ($body === false || $status !== 200) throw new \RuntimeException('OSRM request failed');
        return (string)$body;
    }
}
