<?php
declare(strict_types=1);
namespace CourierFlow\Repositories;

use PDO;

// DAL for WP3 dispatch proposals. Times are always taken from the database clock (NOW()).
final class DispatchProposalRepository {
    public function __construct(private PDO $pdo) {}

    public function create(int $orderId, int $courierId, int $seconds): int {
        $stmt = $this->pdo->prepare('INSERT INTO dispatch_proposals (order_id, courier_id, status, expires_at) VALUES (:order_id, :courier, \'Pending\', DATE_ADD(NOW(), INTERVAL :secs SECOND))');
        $stmt->bindValue(':order_id', $orderId, PDO::PARAM_INT);
        $stmt->bindValue(':courier', $courierId, PDO::PARAM_INT);
        $stmt->bindValue(':secs', $seconds, PDO::PARAM_INT);
        $stmt->execute();
        return (int)$this->pdo->lastInsertId();
    }

    public function findById(int $id): ?array {
        $stmt = $this->pdo->prepare('SELECT p.*, GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), p.expires_at)) AS seconds_left FROM dispatch_proposals p WHERE p.id = :id');
        $stmt->execute(['id' => $id]);
        return $stmt->fetch() ?: null;
    }

    public function hasPendingForOrder(int $orderId): bool {
        $stmt = $this->pdo->prepare("SELECT 1 FROM dispatch_proposals WHERE order_id = :o AND status = 'Pending' AND expires_at > NOW() LIMIT 1");
        $stmt->execute(['o' => $orderId]);
        return (bool)$stmt->fetchColumn();
    }

    // Marks every overdue proposal as Expired and returns how many were changed.
    public function expireOverdue(): int {
        return $this->pdo->exec("UPDATE dispatch_proposals SET status = 'Expired', responded_at = expires_at WHERE status = 'Pending' AND expires_at <= NOW()");
    }

    public function findPendingForCourier(int $courierId): array {
        $stmt = $this->pdo->prepare("SELECT p.id AS proposal_id, p.expires_at, GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), p.expires_at)) AS seconds_left, o.*
            FROM dispatch_proposals p JOIN orders o ON o.id = p.order_id
            WHERE p.courier_id = :c AND p.status = 'Pending' AND p.expires_at > NOW() ORDER BY p.expires_at");
        $stmt->execute(['c' => $courierId]);
        return $stmt->fetchAll();
    }

    // Accept only if the proposal is still pending, not expired and belongs to this courier.
    public function respond(int $proposalId, int $courierId, string $status): bool {
        $stmt = $this->pdo->prepare("UPDATE dispatch_proposals SET status = :status, responded_at = NOW()
            WHERE id = :id AND courier_id = :c AND status = 'Pending' AND expires_at > NOW()");
        $stmt->execute(['status' => $status, 'id' => $proposalId, 'c' => $courierId]);
        return $stmt->rowCount() === 1;
    }

    // Couriers who declined or ignored this order recently: they are skipped in the next round.
    public function recentlyRefusedCourierIds(int $orderId, int $minutes): array {
        $stmt = $this->pdo->prepare("SELECT DISTINCT courier_id FROM dispatch_proposals
            WHERE order_id = :o AND status IN ('Declined','Expired') AND responded_at > DATE_SUB(NOW(), INTERVAL :m MINUTE)");
        $stmt->bindValue(':o', $orderId, PDO::PARAM_INT);
        $stmt->bindValue(':m', $minutes, PDO::PARAM_INT);
        $stmt->execute();
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function historyForOrder(int $orderId): array {
        $stmt = $this->pdo->prepare('SELECT id, courier_id, status, expires_at, responded_at FROM dispatch_proposals WHERE order_id = :o ORDER BY id');
        $stmt->execute(['o' => $orderId]);
        return $stmt->fetchAll();
    }
}
