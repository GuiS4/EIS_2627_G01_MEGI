<?php
declare(strict_types=1);
namespace CourierFlow\Services;

use CourierFlow\Geo\Geo;
use CourierFlow\Geo\RoutingProvider;
use CourierFlow\Repositories\OrderRepository;
use CourierFlow\Repositories\RouteRepository;
use CourierFlow\Repositories\UserRepository;
use CourierFlow\Repositories\VehicleRepository;
use CourierFlow\Support\LogisticsException;
use CourierFlow\Support\Transaction;
use PDO;

/**
 * WP2 - Route Pooling & Merging (1 route : N orders).
 *
 * A courier combines several accepted orders into one route. Inside a single transaction the service:
 *   1. checks the vehicle is approved, has valid documents and is not used by another active route;
 *   2. sums the weight (measured weight if known, otherwise declared) and volume of all orders and
 *      rejects the route if either total exceeds the vehicle type's max_weight_kg / max_volume_m3;
 *   3. creates the route, attaches the orders and stores the ordered pickup/drop-off stops;
 *   4. asks OSRM for the road distance of the whole multi-stop route.
 */
final class RouteService {
    public function __construct(
        private PDO $pdo,
        private RouteRepository $routes,
        private OrderRepository $orders,
        private VehicleRepository $vehicles,
        private UserRepository $users,
        private RoutingProvider $routing,
    ) {}

    /** What the courier can pool right now: accepted orders not on a route + usable vehicles. */
    public function poolCandidates(int $courierId): array {
        return [
            'orders' => array_map([OrderService::class, 'publicView'], $this->orders->findAcceptedNotRouted($courierId)),
            'vehicles' => array_map(fn($v) => [
                'id' => (int)$v['id'], 'model' => $v['model'], 'license_plate' => $v['license_plate'],
                'vehicle_type' => $v['vehicle_type'], 'max_weight_kg' => (float)$v['max_weight_kg'],
                'max_volume_m3' => (float)$v['max_volume_m3'], 'in_use' => (bool)$v['in_use'],
            ], $this->vehicles->findUsable()),
            'active_route' => $this->routes->findActiveForCourier($courierId),
        ];
    }

    /** Capacity check: pure function so it can be unit-tested and reused by preview() and create(). */
    public static function checkCapacity(array $vehicle, array $orders): array {
        $weight = 0.0; $volume = 0.0;
        foreach ($orders as $o) {
            $weight += (float)($o['actual_weight_kg'] ?? $o['declared_weight_kg']);
            $volume += (float)$o['volume_m3'];
        }
        $maxWeight = (float)$vehicle['max_weight_kg'];
        $maxVolume = (float)$vehicle['max_volume_m3'];
        $problems = [];
        if ($weight > $maxWeight) $problems[] = sprintf('Total weight %.2f kg exceeds the %s limit of %.2f kg', $weight, $vehicle['vehicle_type'], $maxWeight);
        if ($volume > $maxVolume) $problems[] = sprintf('Total volume %.3f m3 exceeds the %s limit of %.3f m3', $volume, $vehicle['vehicle_type'], $maxVolume);
        return [
            'fits' => !$problems,
            'problems' => $problems,
            'total_weight_kg' => round($weight, 3), 'max_weight_kg' => $maxWeight,
            'total_volume_m3' => round($volume, 5), 'max_volume_m3' => $maxVolume,
            'weight_usage_pct' => round($weight / $maxWeight * 100, 1),
            'volume_usage_pct' => round($volume / $maxVolume * 100, 1),
        ];
    }

    /** Live check for the UI while the courier ticks orders (nothing is saved). */
    public function preview(int $courierId, int $vehicleId, array $orderIds): array {
        $vehicle = $this->vehicles->findById($vehicleId) ?? throw LogisticsException::notFound('Vehicle');
        $orders = array_filter(array_map(fn($id) => $this->orders->findById((int)$id), $orderIds));
        foreach ($orders as $o) {
            if ((int)$o['courier_id'] !== $courierId) throw LogisticsException::forbidden('You can only pool orders you accepted');
        }
        return self::checkCapacity($vehicle, $orders);
    }

    public function create(int $courierId, int $vehicleId, array $orderIds): array {
        if (!$orderIds) throw LogisticsException::invalid('Select at least one order');
        $routeId = Transaction::run($this->pdo, function () use ($courierId, $vehicleId, $orderIds) {
            if ($this->routes->findActiveForCourier($courierId)) {
                throw LogisticsException::conflict('Finish or cancel your current route before creating a new one');
            }
            $vehicle = $this->vehicles->findById($vehicleId) ?? throw LogisticsException::notFound('Vehicle');
            $today = date('Y-m-d');
            if ($vehicle['approval_status'] !== 'Approved' || $vehicle['insurance_expiry_date'] < $today || $vehicle['inspection_expiry_date'] < $today) {
                throw LogisticsException::invalid('This vehicle is not approved or its documents have expired');
            }
            if ($this->routes->isVehicleBusy($vehicleId)) throw LogisticsException::conflict('This vehicle is already on another active route');

            $orders = $this->orders->findManyForUpdate($orderIds); // row locks: nobody else can grab them now
            if (count($orders) !== count(array_unique(array_map('intval', $orderIds)))) throw LogisticsException::notFound('One or more orders');
            foreach ($orders as $o) {
                if ((int)$o['courier_id'] !== $courierId) throw LogisticsException::forbidden("Order #{$o['id']} was not accepted by you");
                if ($o['status'] !== 'Initiated' || $o['route_id'] !== null) throw LogisticsException::conflict("Order #{$o['id']} is not available for pooling");
                if ($o['payment_status'] !== 'Paid') throw LogisticsException::conflict("Order #{$o['id']} is not paid");
            }
            $capacity = self::checkCapacity($vehicle, $orders);
            if (!$capacity['fits']) throw LogisticsException::invalid('Vehicle capacity exceeded', $capacity);

            $routeId = $this->routes->create($courierId, $vehicleId);
            foreach ($orders as $o) {
                if (!$this->routes->attachOrder($routeId, (int)$o['id'])) throw LogisticsException::conflict("Order #{$o['id']} was just taken");
            }
            $courier = $this->users->findById($courierId);
            $start = $courier && $courier['last_lat'] !== null ? [(float)$courier['last_lat'], (float)$courier['last_lng']] : null;
            $sequence = 1;
            foreach (self::planStops($orders, $start) as $stop) {
                $this->routes->addStop($routeId, $stop['order_id'], $sequence++, $stop['type'], $stop['lat'], $stop['lng']);
            }
            return $routeId;
        });
        // Outside the transaction: the OSRM call can take a few seconds and must not hold row locks.
        $stops = $this->routes->findStops($routeId);
        $road = $this->routing->route(array_map(fn($s) => [(float)$s['latitude'], (float)$s['longitude']], $stops));
        $this->routes->setDistance($routeId, $road['distance_km']);
        return $this->detail(['id' => $courierId, 'role' => 'courier'], $routeId, $road);
    }

    /**
     * Orders the stops with a "nearest next stop" rule. A drop-off can only be visited after
     * its own pickup, so the courier never delivers a parcel they have not collected yet.
     * @return array<int, array{order_id:int, type:string, lat:float, lng:float}>
     */
    public static function planStops(array $orders, ?array $start): array {
        $pending = [];
        foreach ($orders as $o) {
            $pending[] = ['order_id' => (int)$o['id'], 'type' => 'Pickup', 'lat' => (float)$o['origin_lat'], 'lng' => (float)$o['origin_lng']];
            $pending[] = ['order_id' => (int)$o['id'], 'type' => 'Dropoff', 'lat' => (float)$o['destination_lat'], 'lng' => (float)$o['destination_lng']];
        }
        $picked = [];
        $plan = [];
        $position = $start ?? [$pending[0]['lat'], $pending[0]['lng']];
        while ($pending) {
            $bestKey = null; $bestDistance = INF;
            foreach ($pending as $key => $stop) {
                if ($stop['type'] === 'Dropoff' && !isset($picked[$stop['order_id']])) continue; // not collected yet
                $d = Geo::haversineKm($position[0], $position[1], $stop['lat'], $stop['lng']);
                if ($d < $bestDistance) { $bestDistance = $d; $bestKey = $key; }
            }
            $next = $pending[$bestKey];
            unset($pending[$bestKey]);
            if ($next['type'] === 'Pickup') $picked[$next['order_id']] = true;
            $plan[] = $next;
            $position = [$next['lat'], $next['lng']];
        }
        return $plan;
    }

    public function listForCourier(int $courierId): array {
        return $this->routes->findByCourier($courierId);
    }

    /** Route with its orders, stops and the OSRM road geometry for Leaflet. */
    public function detail(array $user, int $routeId, ?array $road = null): array {
        $route = $this->routes->findById($routeId);
        if (!$route || ((int)$route['courier_id'] !== $user['id'] && !in_array($user['role'], ['staff', 'admin'], true))) {
            throw LogisticsException::notFound('Route');
        }
        $stops = $this->routes->findStops($routeId);
        $orders = $this->routes->findOrders($routeId);
        $statusByOrder = array_column($orders, 'status', 'id');
        $road ??= $this->routing->route(array_map(fn($s) => [(float)$s['latitude'], (float)$s['longitude']], $stops));
        $vehicle = $this->vehicles->findById((int)$route['vehicle_id']);
        return [
            'route' => [
                'id' => (int)$route['id'], 'status' => $route['status'], 'courier_id' => (int)$route['courier_id'],
                'total_distance_km' => $route['total_distance_km'] === null ? null : (float)$route['total_distance_km'],
                'started_at' => $route['started_at'], 'completed_at' => $route['completed_at'], 'created_at' => $route['created_at'],
            ],
            'vehicle' => $vehicle ? ['id' => (int)$vehicle['id'], 'model' => $vehicle['model'], 'license_plate' => $vehicle['license_plate'], 'vehicle_type' => $vehicle['vehicle_type']] : null,
            'capacity' => $vehicle ? self::checkCapacity($vehicle, $orders) : null,
            'orders' => array_map([OrderService::class, 'publicView'], $orders),
            'stops' => array_map(fn($s) => [
                'id' => (int)$s['id'], 'sequence' => (int)$s['stop_sequence'], 'type' => $s['stop_type'],
                'order_id' => (int)$s['order_id'], 'order_status' => $statusByOrder[$s['order_id']] ?? null,
                'lat' => (float)$s['latitude'], 'lng' => (float)$s['longitude'], 'arrived_at' => $s['arrived_at'],
            ], $stops),
            'map' => ['geometry' => $road['geometry'], 'distance_km' => $road['distance_km'], 'duration_min' => $road['duration_min'], 'source' => $road['source']],
        ];
    }

    public function start(int $courierId, int $routeId): array {
        Transaction::run($this->pdo, function () use ($courierId, $routeId) {
            $route = $this->ownedRouteForUpdate($courierId, $routeId);
            if ($route['status'] !== 'Initiated') throw LogisticsException::conflict('Only an Initiated route can be started');
            $this->routes->setStatus($routeId, 'In Progress');
            $this->orders->setStatusForRoute($routeId, 'Initiated', 'In Progress');
        });
        return $this->detail(['id' => $courierId, 'role' => 'courier'], $routeId);
    }

    /** Cancel a route that has not started: the orders go back to the courier's accepted list. */
    public function cancel(int $courierId, int $routeId): array {
        Transaction::run($this->pdo, function () use ($courierId, $routeId) {
            $route = $this->ownedRouteForUpdate($courierId, $routeId);
            if ($route['status'] !== 'Initiated') throw LogisticsException::conflict('Only a route that has not started can be cancelled');
            $this->routes->deleteStops($routeId);
            $this->orders->detachFromRoute($routeId);
            $this->routes->setStatus($routeId, 'Cancelled');
        });
        return ['cancelled' => true];
    }

    /**
     * The courier reached a stop. Pickup: just recorded. Drop-off: the order is Completed, an e-POD
     * row is written and the courier's position becomes this drop-off (used by WP3 dispatch).
     * When every order of the route is finished, the route is Completed automatically.
     */
    public function completeStop(int $courierId, int $routeId, int $stopId, ?string $signature = null): array {
        Transaction::run($this->pdo, function () use ($courierId, $routeId, $stopId, $signature) {
            $route = $this->ownedRouteForUpdate($courierId, $routeId);
            if ($route['status'] !== 'In Progress') throw LogisticsException::conflict('Start the route first');
            $stop = $this->routes->findStop($routeId, $stopId) ?? throw LogisticsException::notFound('Stop');
            if ($stop['arrived_at'] !== null) throw LogisticsException::conflict('This stop is already done');
            $order = $this->orders->findByIdForUpdate((int)$stop['order_id']);
            if ($order['status'] === 'RTO Hold') throw LogisticsException::conflict('Order is on RTO hold: halt this delivery until the client settles the fee');
            if ($order['status'] !== 'In Progress') throw LogisticsException::conflict("Order #{$order['id']} is {$order['status']}");

            if ($stop['stop_type'] === 'Pickup' && $order['actual_weight_kg'] === null) {
                throw LogisticsException::conflict('Weigh the parcel before collecting it');
            }
            if ($stop['stop_type'] === 'Dropoff') {
                $pickupDone = false;
                foreach ($this->routes->findStops($routeId) as $s) {
                    if ((int)$s['order_id'] === (int)$order['id'] && $s['stop_type'] === 'Pickup' && $s['arrived_at'] !== null) $pickupDone = true;
                }
                if (!$pickupDone) throw LogisticsException::conflict('Collect the parcel (pickup stop) before the drop-off');
                if ($order['actual_weight_kg'] === null) throw LogisticsException::conflict('Weigh the parcel before delivering it');
            }
            $this->routes->markStopArrived($stopId);
            if ($stop['stop_type'] === 'Dropoff') {
                $this->orders->setStatus((int)$order['id'], 'Completed');
                $this->orders->recordDelivery((int)$order['id'], $courierId, self::storeSignature((int)$order['id'], $signature));
                $this->users->updateLastPosition($courierId, (float)$stop['latitude'], (float)$stop['longitude']);
            }
            $this->completeRouteIfFinished($routeId);
        });
        return $this->detail(['id' => $courierId, 'role' => 'courier'], $routeId);
    }

    /** Completed or Cancelled (returned to origin) orders count as finished. */
    public function completeRouteIfFinished(int $routeId): bool {
        $route = $this->routes->findById($routeId);
        if (!$route || $route['status'] !== 'In Progress') return false;
        foreach ($this->routes->findOrders($routeId) as $o) {
            if (!in_array($o['status'], ['Completed', 'Cancelled'], true)) return false;
        }
        $this->routes->setStatus($routeId, 'Completed');
        return true;
    }

    private function ownedRouteForUpdate(int $courierId, int $routeId): array {
        $route = $this->routes->findByIdForUpdate($routeId);
        if (!$route || (int)$route['courier_id'] !== $courierId) throw LogisticsException::notFound('Route');
        return $route;
    }

    /** Saves the e-POD signature (a PNG data URL from the signature pad) and returns its relative path. */
    private static function storeSignature(int $orderId, ?string $dataUrl): ?string {
        if (!$dataUrl || !preg_match('#^data:image/png;base64,([A-Za-z0-9+/=]+)$#', $dataUrl, $m)) return null;
        $png = base64_decode($m[1], true);
        if ($png === false || strlen($png) > 2_000_000 || !str_starts_with($png, "\x89PNG")) return null;
        $dir = dirname(__DIR__, 3) . '/uploads/pod';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) return null;
        $name = sprintf('order-%d-%s.png', $orderId, bin2hex(random_bytes(4)));
        return @file_put_contents("$dir/$name", $png) === false ? null : "uploads/pod/$name";
    }
}
