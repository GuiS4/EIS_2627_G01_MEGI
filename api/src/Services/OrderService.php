<?php
declare(strict_types=1);
namespace CourierFlow\Services;

use CourierFlow\Config;
use CourierFlow\Geo\Geo;
use CourierFlow\Geo\RoutingProvider;
use CourierFlow\Repositories\OrderRepository;
use CourierFlow\Repositories\PaymentRepository;
use CourierFlow\Repositories\ProductRepository;
use CourierFlow\Repositories\ReweightingRepository;
use CourierFlow\Repositories\RouteRepository;
use CourierFlow\Support\LogisticsException;
use CourierFlow\Support\Transaction;
use PDO;

/** Client side of the logistics flow: price quote, order creation, order tracking. */
final class OrderService {
    public function __construct(
        private PDO $pdo,
        private OrderRepository $orders,
        private RouteRepository $routes,
        private ReweightingRepository $incidents,
        private PaymentRepository $payments,
        private PricingService $pricing,
        private RoutingProvider $routing,
        private DispatchService $dispatch,
        private ProductRepository $products,
    ) {}

    /**
     * Validates the shipment input and prices it using the OSRM road distance.
     * When the client sends product_ids, weight and volume are the totals of those products.
     */
    public function quote(array $in, ?int $clientId = null): array {
        if (!isset($in['_products'])) $in = $this->withProductTotals($in, $clientId);
        [$oLat, $oLng] = Geo::assertCoordinates($in['origin_lat'] ?? null, $in['origin_lng'] ?? null, 'Origin');
        [$dLat, $dLng] = Geo::assertCoordinates($in['destination_lat'] ?? null, $in['destination_lng'] ?? null, 'Destination');
        $weight = $in['weight_kg'] ?? null;
        $volume = $in['volume_m3'] ?? null;
        if (!is_numeric($weight) || (float)$weight <= 0 || (float)$weight > 5000) throw LogisticsException::invalid('weight_kg must be between 0 and 5000');
        if (!is_numeric($volume) || (float)$volume <= 0 || (float)$volume > 30) throw LogisticsException::invalid('volume_m3 must be between 0 and 30');
        $road = $this->routing->route([[$oLat, $oLng], [$dLat, $dLng]]);
        $quote = $this->pricing->quote($road['distance_km'], (float)$weight, (float)$volume);
        $quote['distance_source'] = $road['source'];
        $quote['geometry'] = $road['geometry'];
        return $quote;
    }

    public function create(int $clientId, array $in): array {
        $origin = trim((string)($in['origin_address'] ?? ''));
        $destination = trim((string)($in['destination_address'] ?? ''));
        if ($origin === '' || $destination === '' || mb_strlen($origin) > 255 || mb_strlen($destination) > 255) {
            throw LogisticsException::invalid('origin_address and destination_address are required (max 255 chars)');
        }
        $in = $this->withProductTotals($in, $clientId);
        $quote = $this->quote($in);
        $id = Transaction::run($this->pdo, function () use ($clientId, $in, $origin, $destination, $quote) {
            $id = $this->orders->create([
                'client_id' => $clientId,
                'origin_address' => $origin, 'destination_address' => $destination,
                'origin_lat' => (float)$in['origin_lat'], 'origin_lng' => (float)$in['origin_lng'],
                'destination_lat' => (float)$in['destination_lat'], 'destination_lng' => (float)$in['destination_lng'],
                'distance_km' => $quote['distance_km'], 'declared_weight_kg' => (float)$in['weight_kg'],
                'volume_m3' => (float)$in['volume_m3'], 'total_price' => $quote['total_price'],
            ]);
            foreach ($in['_products'] as $p) $this->products->attachToOrder($id, (int)$p['id']);
            return $id;
        });
        unset($quote['geometry']);
        return ['order' => $this->enrich([self::publicView($this->orders->findById($id))])[0], 'pricing' => $quote];
    }

    /** Replaces weight_kg / volume_m3 by the totals of the client's selected products (if any were sent). */
    private function withProductTotals(array $in, ?int $clientId): array {
        $in['_products'] = [];
        $ids = array_values(array_filter(array_map('intval', is_array($in['product_ids'] ?? null) ? $in['product_ids'] : []), fn($id) => $id > 0));
        if (!$ids) return $in;
        if ($clientId === null) throw new LogisticsException('Please log in first', 401);
        $products = $this->products->findManyForClient($clientId, $ids);
        if (count($products) !== count(array_unique($ids))) throw LogisticsException::notFound('One or more products');
        $in['weight_kg'] = round(array_sum(array_map(fn($p) => (float)$p['weight_kg'], $products)), 3);
        $in['volume_m3'] = round(array_sum(array_map(fn($p) => (float)$p['volume_m3'], $products)), 5);
        $in['_products'] = $products;
        return $in;
    }

    public function listForClient(int $clientId): array {
        return $this->enrich(array_map(fn($o) => $this->withRtoInfo(self::publicView($o)), $this->orders->findByClient($clientId)));
    }

    /** Orders the courier accepted (all statuses): the courier's active work and delivery history. */
    public function listForCourier(int $courierId): array {
        return $this->enrich(array_map(fn($o) => $this->withRtoInfo(self::publicView($o)), $this->orders->findByCourier($courierId)));
    }

    /** All orders for the admin route table (newest first). */
    public function listAll(int $limit = 200): array {
        $rows = $this->orders->findRecent($limit);
        $views = array_map(fn($o) => self::publicView($o) + ['client_name' => $o['client_name']], $rows);
        return $this->enrich($views);
    }

    /**
     * Adds what the old Sprint 1 screens showed: products, courier, vehicle, e-POD signature and a timeline.
     * @param list<array> $views publicView() arrays
     */
    public function enrich(array $views): array {
        $ids = array_column($views, 'id');
        $products = $this->products->findForOrders($ids);
        $tracking = $this->orders->findTrackingInfo($ids);
        foreach ($views as &$v) {
            $t = $tracking[$v['id']] ?? [];
            $v['products'] = array_map(fn($p) => [
                'id' => (int)$p['id'], 'description' => $p['description'], 'category' => $p['category'],
                'weight_kg' => (float)$p['weight_kg'], 'volume_m3' => (float)$p['volume_m3'], 'quantity' => (int)$p['quantity'],
            ], $products[$v['id']] ?? []);
            $v['courier_name'] = $t['courier_name'] ?? null;
            $v['vehicle'] = !empty($t['vehicle_model'])
                ? ['model' => $t['vehicle_model'], 'license_plate' => $t['license_plate'], 'vehicle_type' => $t['vehicle_type']] : null;
            $v['route_status'] = $t['route_status'] ?? null;
            $v['signature_url'] = $t['signature_path'] ?? null;
            $v['delivered_at'] = $t['delivered_at'] ?? null;
            $v['passed_count'] = (int)($t['passed_count'] ?? 0);
            $events = [
                ['label' => 'Order created', 'at' => $v['created_at']],
                ['label' => 'Paid', 'at' => $t['paid_at'] ?? null],
                ['label' => 'Accepted by ' . ($t['courier_name'] ?? 'courier'), 'at' => $t['accepted_at'] ?? null],
                ['label' => 'Route started', 'at' => $t['started_at'] ?? null],
                ['label' => 'Parcel collected', 'at' => $t['picked_up_at'] ?? null],
                ['label' => 'Weight discrepancy (RTO)', 'at' => $t['rto_at'] ?? null],
                ['label' => $v['status'] === 'Cancelled' ? 'Returned to origin' : 'Delivered', 'at' => $t['delivered_at'] ?? null],
            ];
            $events = array_values(array_filter($events, fn($e) => $e['at'] !== null));
            usort($events, fn($a, $b) => strcmp((string)$a['at'], (string)$b['at']));
            $v['timeline'] = $events;
        }
        return $views;
    }

    /** One order, visible to its client, its courier, and staff/admin. */
    public function detail(array $user, int $orderId): array {
        $order = $this->orders->findById($orderId);
        if (!$order) throw LogisticsException::notFound('Order');
        $isOwner = (int)$order['client_id'] === $user['id'];
        $isCourier = $order['courier_id'] !== null && (int)$order['courier_id'] === $user['id'];
        if (!$isOwner && !$isCourier && !in_array($user['role'], ['staff', 'admin'], true)) throw LogisticsException::notFound('Order');
        $view = $this->enrich([$this->withRtoInfo(self::publicView($order))])[0];
        $view['incidents'] = $this->incidents->findForOrder($orderId);
        $view['route_stops'] = $order['route_id'] ? array_values(array_filter(
            $this->routes->findStops((int)$order['route_id']), fn($s) => (int)$s['order_id'] === $orderId)) : [];
        return $view;
    }

    /**
     * STAND-IN for the MockGateway payment (WP1), so the logistics flow can be demonstrated.
     * The real payment module should, after a successful payment, set the order to Paid and call
     * DispatchService::dispatchOrder($orderId) exactly like this method does.
     */
    public function demoPay(int $clientId, int $orderId): array {
        if (!Config::demoPaymentsEnabled()) throw LogisticsException::forbidden('Demo payments are disabled');
        Transaction::run($this->pdo, function () use ($clientId, $orderId) {
            $order = $this->orders->findByIdForUpdate($orderId);
            if (!$order || (int)$order['client_id'] !== $clientId) throw LogisticsException::notFound('Order');
            if ($order['payment_status'] === 'Paid') throw LogisticsException::conflict('Order is already paid');
            $paymentId = $this->payments->createPending($orderId, number_format((float)$order['total_price'], 2, '.', ''));
            $this->payments->finalize($paymentId, 'Succeeded', 'DEMO-' . bin2hex(random_bytes(6)));
            $this->orders->setPaymentStatus($orderId, 'Paid');
        });
        $proposal = $this->dispatch->dispatchOrder($orderId);
        return ['order' => self::publicView($this->orders->findById($orderId)), 'dispatched' => $proposal !== null];
    }

    private function withRtoInfo(array $view): array {
        $view['rto'] = null;
        if ($view['status'] === 'RTO Hold') {
            $incident = $this->incidents->findOpenForOrder($view['id']);
            if ($incident) $view['rto'] = ReweighService::explain($incident);
        }
        return $view;
    }

    /** Converts a DB row to the JSON shape the frontend uses (numbers as numbers). */
    public static function publicView(array $o): array {
        $num = fn($v) => $v === null ? null : (float)$v;
        return [
            'id' => (int)$o['id'],
            'client_id' => (int)$o['client_id'],
            'courier_id' => isset($o['courier_id']) ? (int)$o['courier_id'] : null,
            'route_id' => isset($o['route_id']) ? (int)$o['route_id'] : null,
            'status' => $o['status'],
            'payment_status' => $o['payment_status'],
            'origin_address' => $o['origin_address'],
            'destination_address' => $o['destination_address'],
            'origin' => [(float)$o['origin_lat'], (float)$o['origin_lng']],
            'destination' => [(float)$o['destination_lat'], (float)$o['destination_lng']],
            'distance_km' => $num($o['distance_km']),
            'declared_weight_kg' => $num($o['declared_weight_kg']),
            'actual_weight_kg' => $num($o['actual_weight_kg']),
            'volume_m3' => $num($o['volume_m3']),
            'total_price' => $num($o['total_price']),
            'balance_due' => $num($o['balance_due']),
            'created_at' => $o['created_at'],
        ];
    }
}
