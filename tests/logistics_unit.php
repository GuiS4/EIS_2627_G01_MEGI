<?php
declare(strict_types=1);
// Unit tests for the logistics engine's pure business rules. No database needed:  php tests/logistics_unit.php
require __DIR__ . '/../api/src/bootstrap.php';

use CourierFlow\Geo\Geo;
use CourierFlow\Geo\StraightLineRouting;
use CourierFlow\Services\PricingService;
use CourierFlow\Services\RouteService;

$failures = 0;
function ok(bool $condition, string $label): void {
    global $failures;
    echo ($condition ? 'PASS' : 'FAIL') . ": $label\n";
    if (!$condition) $failures++;
}
function near(float $a, float $b, float $eps = 0.001): bool { return abs($a - $b) < $eps; }

// ---- Pricing: the worked example from the Sprint 2 spec (section 5.2) ----
$settings = ['base_fee' => 2.50, 'rate_per_km' => 0.40, 'rate_per_kg' => 0.30, 'volumetric_factor' => 200];
$q = PricingService::calculate($settings, 15.0, 3.0, 0.02);
ok(near($q['volumetric_weight_kg'], 4.0), 'Step 1: 0.02 m3 x 200 = 4.0 kg volumetric');
ok(near($q['chargeable_weight_kg'], 4.0), 'Step 2: MAX(3.0, 4.0) = 4.0 kg chargeable');
ok(near($q['distance_fee'], 6.00), 'Step 3: 15 km x 0.40 = 6.00');
ok(near($q['weight_fee'], 1.20), 'Step 4: 4 kg x 0.30 = 1.20');
ok(near($q['total_price'], 9.70), 'Step 5: total = 9.70 EUR');
$heavy = PricingService::calculate($settings, 15.0, 10.0, 0.02);
ok(near($heavy['chargeable_weight_kg'], 10.0) && near($heavy['total_price'], 11.50), 'Actual weight wins when heavier than volumetric (11.50 EUR)');
try { PricingService::calculate($settings, 5, 0, 0.1); ok(false, 'Zero weight rejected'); } catch (Throwable) { ok(true, 'Zero weight rejected'); }

// ---- Geo ----
ok(abs(Geo::haversineKm(41.1780, -8.5980, 41.1496, -8.6110) - 3.3) < 0.2, 'Haversine FEUP -> Porto centre is about 3.3 km');
$line = (new StraightLineRouting())->route([[41.0, -8.0], [41.1, -8.0], [41.2, -8.0]]);
ok(near($line['distance_km'], 22.239, 0.05) && $line['source'] === 'straight-line', 'Straight-line fallback adds up all legs');

// ---- WP2 capacity check ----
$moto = ['vehicle_type' => 'Moto', 'max_weight_kg' => 40, 'max_volume_m3' => 0.30];
$fits = RouteService::checkCapacity($moto, [
    ['declared_weight_kg' => 15, 'actual_weight_kg' => null, 'volume_m3' => 0.1],
    ['declared_weight_kg' => 20, 'actual_weight_kg' => null, 'volume_m3' => 0.1],
]);
ok($fits['fits'] && near($fits['total_weight_kg'], 35), 'Two orders (35 kg, 0.2 m3) fit a Moto');
$tooHeavy = RouteService::checkCapacity($moto, [
    ['declared_weight_kg' => 15, 'actual_weight_kg' => 30, 'volume_m3' => 0.1],
    ['declared_weight_kg' => 20, 'actual_weight_kg' => null, 'volume_m3' => 0.1],
]);
ok(!$tooHeavy['fits'] && count($tooHeavy['problems']) === 1, 'Measured weight is used: 50 kg rejected for a Moto');
$tooBig = RouteService::checkCapacity($moto, [['declared_weight_kg' => 50, 'actual_weight_kg' => null, 'volume_m3' => 0.5]]);
ok(!$tooBig['fits'] && count($tooBig['problems']) === 2, 'Both weight and volume problems reported');

// ---- WP2 stop planning: never deliver before pickup ----
$orders = [
    ['id' => 1, 'origin_lat' => 41.20, 'origin_lng' => -8.60, 'destination_lat' => 41.10, 'destination_lng' => -8.60],
    ['id' => 2, 'origin_lat' => 41.15, 'origin_lng' => -8.60, 'destination_lat' => 41.21, 'destination_lng' => -8.60],
];
$plan = RouteService::planStops($orders, [41.16, -8.60]);
$labels = array_map(fn($s) => $s['type'][0] . $s['order_id'], $plan);
ok(count($plan) === 4, 'Two orders give four stops');
$validOrder = true;
foreach ([1, 2] as $id) {
    if (array_search("P$id", $labels, true) > array_search("D$id", $labels, true)) $validOrder = false;
}
ok($validOrder, 'Each pickup comes before its drop-off (' . implode(' > ', $labels) . ')');
ok($labels === ['P2', 'P1', 'D2', 'D1'], 'Nearest-next order from the courier position is P2 > P1 > D2 > D1');

echo $failures === 0 ? "ALL UNIT TESTS PASSED\n" : "$failures UNIT TEST(S) FAILED\n";
exit($failures === 0 ? 0 : 1);
