<?php
declare(strict_types=1);
namespace CourierFlow\Repositories;

use PDO;
use InvalidArgumentException;

final class OrderRepository {
    public function __construct(private PDO $pdo) {}

    public function findById(int $id): ?array {
        $stmt = $this->pdo->prepare('SELECT * FROM orders WHERE id = :id');
        $stmt->execute(['id' => $id]);
        return $stmt->fetch() ?: null;
    }

    public function findByClient(int $clientId): array {
        $stmt = $this->pdo->prepare('SELECT * FROM orders WHERE client_id = :client ORDER BY created_at DESC, id DESC');
        $stmt->execute(['client' => $clientId]);
        return $stmt->fetchAll();
    }

    public function findPaidAvailable(int $limit = 50): array {
        if ($limit < 1 || $limit > 500) throw new InvalidArgumentException('Limit must be 1..500');
        $stmt = $this->pdo->prepare("SELECT * FROM orders WHERE payment_status = 'Paid' AND status = 'Pending' AND route_id IS NULL ORDER BY created_at ASC, id ASC LIMIT :lim");
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function create(array $data): int {
        $required = ['client_id','origin_address','destination_address','origin_lat','origin_lng','destination_lat','destination_lng','distance_km','declared_weight_kg','volume_m3','total_price'];
        foreach ($required as $field) {
            if (!isset($data[$field]) || $data[$field] === '') throw new InvalidArgumentException("Missing order field: $field");
        }
        $stmt = $this->pdo->prepare('INSERT INTO orders (client_id,origin_address,destination_address,origin_lat,origin_lng,destination_lat,destination_lng,distance_km,declared_weight_kg,volume_m3,total_price) VALUES (:client_id,:origin_address,:destination_address,:origin_lat,:origin_lng,:destination_lat,:destination_lng,:distance_km,:declared_weight_kg,:volume_m3,:total_price)');
        $stmt->execute(array_intersect_key($data, array_flip($required)));
        return (int)$this->pdo->lastInsertId();
    }

    public function setPaymentStatus(int $id, string $status): bool {
        if (!in_array($status, ['Unpaid', 'Pending', 'Paid', 'Failed'], true)) throw new InvalidArgumentException('Invalid payment status');
        $stmt = $this->pdo->prepare('UPDATE orders SET payment_status = :status WHERE id = :id');
        $stmt->execute(['status' => $status, 'id' => $id]);
        return $stmt->rowCount() > 0;
    }

    public function updateUnpaidPending(int $id, array $data): bool {
        $stmt = $this->pdo->prepare("UPDATE orders
            SET origin_address = :origin_address,
                destination_address = :destination_address,
                origin_lat = :origin_lat,
                origin_lng = :origin_lng,
                destination_lat = :destination_lat,
                destination_lng = :destination_lng,
                distance_km = :distance_km,
                declared_weight_kg = :declared_weight_kg,
                volume_m3 = :volume_m3,
                total_price = :total_price
            WHERE id = :id AND status = 'Pending' AND payment_status IN ('Unpaid', 'Failed')");
        $stmt->execute([
            'origin_address' => $data['origin_address'],
            'destination_address' => $data['destination_address'],
            'origin_lat' => $data['origin_lat'],
            'origin_lng' => $data['origin_lng'],
            'destination_lat' => $data['destination_lat'],
            'destination_lng' => $data['destination_lng'],
            'distance_km' => $data['distance_km'],
            'declared_weight_kg' => $data['declared_weight_kg'],
            'volume_m3' => $data['volume_m3'],
            'total_price' => $data['total_price'],
            'id' => $id,
        ]);
        return $stmt->rowCount() > 0;
    }

    public function clearProducts(int $orderId): void {
        $stmt = $this->pdo->prepare('DELETE FROM order_products WHERE order_id = :id');
        $stmt->execute(['id' => $orderId]);
    }

    public function deleteUnpaidPending(int $id): bool {
        $stmt = $this->pdo->prepare("DELETE FROM orders WHERE id = :id AND status = 'Pending' AND payment_status IN ('Unpaid', 'Failed')");
        $stmt->execute(['id' => $id]);
        return $stmt->rowCount() === 1;
    }


    // ---------------------------------------------------------------------
    // Logistics engine (WP2, WP3, WP4)
    // ---------------------------------------------------------------------

    // Locks the row until the transaction ends so two couriers cannot change the same order at once.
    public function findByIdForUpdate(int $id): ?array {
        $stmt = $this->pdo->prepare('SELECT * FROM orders WHERE id = :id FOR UPDATE');
        $stmt->execute(['id' => $id]);
        return $stmt->fetch() ?: null;
    }

    public function findManyForUpdate(array $ids): array {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) return [];
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare("SELECT * FROM orders WHERE id IN ($marks) ORDER BY id FOR UPDATE");
        $stmt->execute($ids);
        return $stmt->fetchAll();
    }

    // Paid orders still waiting for a courier and without a live proposal.
    public function findAwaitingDispatch(): array {
        return $this->pdo->query("SELECT o.* FROM orders o
            WHERE o.payment_status = 'Paid' AND o.status = 'Pending' AND o.courier_id IS NULL
              AND NOT EXISTS (SELECT 1 FROM dispatch_proposals p WHERE p.order_id = o.id AND p.status = 'Pending' AND p.expires_at > NOW())
            ORDER BY o.created_at, o.id")->fetchAll();
    }

    public function assignCourier(int $orderId, int $courierId): bool {
        $stmt = $this->pdo->prepare("UPDATE orders SET courier_id = :c, status = 'Initiated'
            WHERE id = :id AND courier_id IS NULL AND status = 'Pending' AND payment_status = 'Paid'");
        $stmt->execute(['c' => $courierId, 'id' => $orderId]);
        return $stmt->rowCount() === 1;
    }

    // Orders a courier accepted that are not yet on a route: candidates for pooling.
    public function findAcceptedNotRouted(int $courierId): array {
        $stmt = $this->pdo->prepare("SELECT * FROM orders WHERE courier_id = :c AND route_id IS NULL AND status = 'Initiated' ORDER BY id");
        $stmt->execute(['c' => $courierId]);
        return $stmt->fetchAll();
    }

    public function findByCourier(int $courierId): array {
        $stmt = $this->pdo->prepare('SELECT * FROM orders WHERE courier_id = :c ORDER BY created_at DESC, id DESC');
        $stmt->execute(['c' => $courierId]);
        return $stmt->fetchAll();
    }

    public function setStatusForRoute(int $routeId, string $from, string $to): int {
        $stmt = $this->pdo->prepare('UPDATE orders SET status = :to WHERE route_id = :r AND status = :from');
        $stmt->execute(['to' => $to, 'r' => $routeId, 'from' => $from]);
        return $stmt->rowCount();
    }

    public function setStatus(int $orderId, string $status): void {
        $stmt = $this->pdo->prepare('UPDATE orders SET status = :s WHERE id = :id');
        $stmt->execute(['s' => $status, 'id' => $orderId]);
    }

    public function detachFromRoute(int $routeId): void {
        $stmt = $this->pdo->prepare('UPDATE orders SET route_id = NULL WHERE route_id = :r');
        $stmt->execute(['r' => $routeId]);
    }

    public function setActualWeight(int $orderId, float $kg): void {
        $stmt = $this->pdo->prepare('UPDATE orders SET actual_weight_kg = :kg WHERE id = :id');
        $stmt->execute(['kg' => $kg, 'id' => $orderId]);
    }

    public function putOnRtoHold(int $orderId, float $balanceDue): void {
        $stmt = $this->pdo->prepare("UPDATE orders SET status = 'RTO Hold', balance_due = :b WHERE id = :id");
        $stmt->execute(['b' => $balanceDue, 'id' => $orderId]);
    }

    public function releaseFromRtoHold(int $orderId, string $newStatus, float $newTotalPrice): void {
        $stmt = $this->pdo->prepare("UPDATE orders SET status = :s, balance_due = 0, total_price = :t WHERE id = :id AND status = 'RTO Hold'");
        $stmt->execute(['s' => $newStatus, 't' => $newTotalPrice, 'id' => $orderId]);
    }

    // e-POD record written when the courier completes the drop-off.
    public function recordDelivery(int $orderId, int $courierId, ?string $signaturePath): void {
        $stmt = $this->pdo->prepare('INSERT INTO proof_of_delivery (order_id, courier_id, signature_path, delivered_at) VALUES (:o, :c, :sig, NOW())
            ON DUPLICATE KEY UPDATE signature_path = VALUES(signature_path), delivered_at = VALUES(delivered_at)');
        $stmt->execute(['o' => $orderId, 'c' => $courierId, 'sig' => $signaturePath]);
    }

    // ---------------------------------------------------------------------
    // Tracking information for the client, courier and admin screens
    // ---------------------------------------------------------------------

    public function findRecent(int $limit = 200): array {
        if ($limit < 1 || $limit > 1000) throw new InvalidArgumentException('Limit must be 1..1000');
        $stmt = $this->pdo->prepare('SELECT o.*, c.name AS client_name FROM orders o JOIN users c ON c.id = o.client_id ORDER BY o.created_at DESC, o.id DESC LIMIT :lim');
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * Who carries each order, on which vehicle, and when each step happened (payment, courier acceptance,
     * route start, pickup, delivery). Used to build the order timeline.
     * @return array<int, array> rows keyed by order id
     */
    public function findTrackingInfo(array $orderIds): array {
        $ids = array_values(array_unique(array_map('intval', $orderIds)));
        if (!$ids) return [];
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare("SELECT o.id, cu.name AS courier_name, r.status AS route_status, r.started_at,
                v.model AS vehicle_model, v.license_plate, t.name AS vehicle_type,
                pod.signature_path, pod.delivered_at,
                (SELECT MIN(p.created_at) FROM payments p WHERE p.order_id = o.id AND p.status = 'Succeeded' AND p.payment_kind = 'Initial') AS paid_at,
                (SELECT MAX(d.responded_at) FROM dispatch_proposals d WHERE d.order_id = o.id AND d.status = 'Accepted') AS accepted_at,
                (SELECT COUNT(*) FROM dispatch_proposals d WHERE d.order_id = o.id AND d.status IN ('Declined','Expired')) AS passed_count,
                (SELECT MAX(s.arrived_at) FROM route_stops s WHERE s.order_id = o.id AND s.stop_type = 'Pickup') AS picked_up_at,
                (SELECT MAX(i.created_at) FROM reweighting_incidents i WHERE i.order_id = o.id) AS rto_at
            FROM orders o
            LEFT JOIN users cu ON cu.id = o.courier_id
            LEFT JOIN routes r ON r.id = o.route_id
            LEFT JOIN vehicles v ON v.id = r.vehicle_id
            LEFT JOIN vehicle_types t ON t.id = v.vehicle_type_id
            LEFT JOIN proof_of_delivery pod ON pod.order_id = o.id
            WHERE o.id IN ($marks)");
        $stmt->execute($ids);
        $rows = [];
        foreach ($stmt->fetchAll() as $row) $rows[(int)$row['id']] = $row;
        return $rows;
    }
}
