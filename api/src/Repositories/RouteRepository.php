<?php
declare(strict_types=1);
namespace CourierFlow\Repositories;

use PDO;

final class RouteRepository {
    public function __construct(private PDO $pdo) {}

    public function findById(int $id): ?array {
        $stmt = $this->pdo->prepare('SELECT * FROM routes WHERE id = :id');
        $stmt->execute(['id' => $id]);
        return $stmt->fetch() ?: null;
    }

    public function findOrders(int $routeId): array {
        $stmt = $this->pdo->prepare('SELECT * FROM orders WHERE route_id = :route ORDER BY id');
        $stmt->execute(['route' => $routeId]);
        return $stmt->fetchAll();
    }

    public function findStops(int $routeId): array {
        $stmt = $this->pdo->prepare('SELECT * FROM route_stops WHERE route_id = :route ORDER BY stop_sequence ASC');
        $stmt->execute(['route' => $routeId]);
        return $stmt->fetchAll();
    }

    public function create(int $courierId, int $vehicleId): int {
        $stmt = $this->pdo->prepare('INSERT INTO routes (courier_id, vehicle_id) VALUES (:courier, :vehicle)');
        $stmt->execute(['courier' => $courierId, 'vehicle' => $vehicleId]);
        return (int)$this->pdo->lastInsertId();
    }

    // Call inside an explicit transaction after checking payment, capacity and assignments in the BLL.
    public function attachOrder(int $routeId, int $orderId): bool {
        $stmt = $this->pdo->prepare('UPDATE orders SET route_id = :route WHERE id = :order AND route_id IS NULL');
        $stmt->execute(['route' => $routeId, 'order' => $orderId]);
        return $stmt->rowCount() === 1;
    }

    public function addStop(int $routeId, int $orderId, int $sequence, string $type, float $latitude, float $longitude): int {
        if (!in_array($type, ['Pickup', 'Dropoff'], true)) throw new \InvalidArgumentException('Invalid stop type');
        $stmt = $this->pdo->prepare('INSERT INTO route_stops (route_id,order_id,stop_sequence,stop_type,latitude,longitude) VALUES (:route,:order_id,:seq,:type,:lat,:lng)');
        $stmt->execute(['route' => $routeId, 'order_id' => $orderId, 'seq' => $sequence, 'type' => $type, 'lat' => $latitude, 'lng' => $longitude]);
        return (int)$this->pdo->lastInsertId();
    }


    public function findByIdForUpdate(int $id): ?array {
        $stmt = $this->pdo->prepare('SELECT * FROM routes WHERE id = :id FOR UPDATE');
        $stmt->execute(['id' => $id]);
        return $stmt->fetch() ?: null;
    }

    public function findByCourier(int $courierId): array {
        $stmt = $this->pdo->prepare('SELECT r.*, v.model AS vehicle_model, v.license_plate, t.name AS vehicle_type,
                (SELECT COUNT(*) FROM orders o WHERE o.route_id = r.id) AS order_count
            FROM routes r JOIN vehicles v ON v.id = r.vehicle_id JOIN vehicle_types t ON t.id = v.vehicle_type_id
            WHERE r.courier_id = :c ORDER BY r.created_at DESC, r.id DESC');
        $stmt->execute(['c' => $courierId]);
        return $stmt->fetchAll();
    }

    public function findActiveForCourier(int $courierId): ?array {
        $stmt = $this->pdo->prepare("SELECT * FROM routes WHERE courier_id = :c AND status IN ('Initiated','In Progress') ORDER BY id DESC LIMIT 1");
        $stmt->execute(['c' => $courierId]);
        return $stmt->fetch() ?: null;
    }

    public function isVehicleBusy(int $vehicleId): bool {
        $stmt = $this->pdo->prepare("SELECT 1 FROM routes WHERE vehicle_id = :v AND status IN ('Initiated','In Progress') LIMIT 1");
        $stmt->execute(['v' => $vehicleId]);
        return (bool)$stmt->fetchColumn();
    }

    public function setDistance(int $routeId, float $km): void {
        $stmt = $this->pdo->prepare('UPDATE routes SET total_distance_km = :km WHERE id = :id');
        $stmt->execute(['km' => $km, 'id' => $routeId]);
    }

    public function setStatus(int $routeId, string $status): void {
        $sql = match ($status) {
            'In Progress' => "UPDATE routes SET status = 'In Progress', started_at = NOW() WHERE id = :id",
            'Completed' => "UPDATE routes SET status = 'Completed', completed_at = NOW() WHERE id = :id",
            'Cancelled' => "UPDATE routes SET status = 'Cancelled', completed_at = NOW() WHERE id = :id",
            default => throw new \InvalidArgumentException('Invalid route status'),
        };
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['id' => $routeId]);
    }

    public function findStop(int $routeId, int $stopId): ?array {
        $stmt = $this->pdo->prepare('SELECT * FROM route_stops WHERE id = :s AND route_id = :r');
        $stmt->execute(['s' => $stopId, 'r' => $routeId]);
        return $stmt->fetch() ?: null;
    }

    public function markStopArrived(int $stopId): bool {
        $stmt = $this->pdo->prepare('UPDATE route_stops SET arrived_at = NOW() WHERE id = :s AND arrived_at IS NULL');
        $stmt->execute(['s' => $stopId]);
        return $stmt->rowCount() === 1;
    }

    public function deleteStops(int $routeId): void {
        $stmt = $this->pdo->prepare('DELETE FROM route_stops WHERE route_id = :r');
        $stmt->execute(['r' => $routeId]);
    }
}
