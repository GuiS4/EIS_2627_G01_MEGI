<?php
declare(strict_types=1);
namespace CourierFlow\Repositories;

use PDO;

// Read-only aggregate queries for the public page and the staff/admin dashboard.
final class StatsRepository {
    public function __construct(private PDO $pdo) {}

    public function routesCompletedToday(): int {
        return (int)$this->pdo->query("SELECT COUNT(*) FROM routes WHERE status = 'Completed' AND DATE(completed_at) = CURRENT_DATE()")->fetchColumn();
    }

    public function approvedCouriers(): int {
        return (int)$this->pdo->query("SELECT COUNT(*) FROM users WHERE role = 'courier' AND approval_status = 'Approved'")->fetchColumn();
    }

    public function couriersOnRoute(): int {
        return (int)$this->pdo->query("SELECT COUNT(DISTINCT courier_id) FROM routes WHERE status IN ('Initiated','In Progress')")->fetchColumn();
    }

    public function vehiclesByType(): array {
        return $this->pdo->query("SELECT t.name AS type, COUNT(v.id) AS total
            FROM vehicle_types t LEFT JOIN vehicles v ON v.vehicle_type_id = t.id AND v.approval_status = 'Approved'
            GROUP BY t.id, t.name ORDER BY t.max_weight_kg")->fetchAll();
    }

    public function ordersByStatus(): array {
        return $this->pdo->query('SELECT status, COUNT(*) AS total FROM orders GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public function paidOrders(): int {
        return (int)$this->pdo->query("SELECT COUNT(*) FROM orders WHERE payment_status = 'Paid'")->fetchColumn();
    }

    public function ordersWithRtoIncident(): int {
        return (int)$this->pdo->query('SELECT COUNT(DISTINCT order_id) FROM reweighting_incidents')->fetchColumn();
    }

    public function averageDeliveryMinutes(): ?float {
        $v = $this->pdo->query('SELECT AVG(TIMESTAMPDIFF(MINUTE, o.created_at, p.delivered_at)) FROM proof_of_delivery p JOIN orders o ON o.id = p.order_id WHERE p.delivered_at IS NOT NULL')->fetchColumn();
        return $v === null ? null : round((float)$v, 1);
    }

    public function revenueByMonth(int $months = 12): array {
        $stmt = $this->pdo->prepare("SELECT DATE_FORMAT(created_at, '%Y-%m') AS month, SUM(amount) AS revenue
            FROM payments WHERE status = 'Succeeded' AND created_at >= DATE_SUB(CURRENT_DATE(), INTERVAL :m MONTH)
            GROUP BY month ORDER BY month");
        $stmt->bindValue(':m', $months, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /** @return array{total:int, approved:int} */
    public function vehicleCounts(): array {
        $row = $this->pdo->query("SELECT COUNT(*) AS total, COALESCE(SUM(approval_status = 'Approved'), 0) AS approved FROM vehicles")->fetch();
        return ['total' => (int)$row['total'], 'approved' => (int)$row['approved']];
    }

    /** @return array{booked:float, completed:float} order value of all paid orders and of delivered ones */
    public function orderValue(): array {
        $row = $this->pdo->query("SELECT COALESCE(SUM(CASE WHEN payment_status = 'Paid' THEN total_price END), 0) AS booked,
                COALESCE(SUM(CASE WHEN status = 'Completed' THEN total_price END), 0) AS completed FROM orders")->fetch();
        return ['booked' => (float)$row['booked'], 'completed' => (float)$row['completed']];
    }
}
