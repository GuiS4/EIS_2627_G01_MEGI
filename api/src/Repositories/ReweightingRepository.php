<?php
declare(strict_types=1);
namespace CourierFlow\Repositories;

use PDO;

// DAL for WP4 re-weighting / Return to Origin incidents.
final class ReweightingRepository {
    public function __construct(private PDO $pdo) {}

    public function create(array $d): int {
        $stmt = $this->pdo->prepare('INSERT INTO reweighting_incidents
            (order_id, reported_by, declared_weight_kg, measured_weight_kg, additional_fee, weight_adjustment, distance_adjustment, resume_status, status)
            VALUES (:order_id, :reported_by, :declared, :measured, :fee, :wadj, :dadj, :resume, \'Awaiting Payment\')');
        $stmt->execute([
            'order_id' => $d['order_id'], 'reported_by' => $d['reported_by'], 'declared' => $d['declared_weight_kg'],
            'measured' => $d['measured_weight_kg'], 'fee' => $d['additional_fee'], 'wadj' => $d['weight_adjustment'],
            'dadj' => $d['distance_adjustment'], 'resume' => $d['resume_status'],
        ]);
        return (int)$this->pdo->lastInsertId();
    }

    public function findOpenForOrder(int $orderId, bool $forUpdate = false): ?array {
        $sql = "SELECT * FROM reweighting_incidents WHERE order_id = :o AND status = 'Awaiting Payment' ORDER BY id DESC LIMIT 1" . ($forUpdate ? ' FOR UPDATE' : '');
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['o' => $orderId]);
        return $stmt->fetch() ?: null;
    }

    public function findForOrder(int $orderId): array {
        $stmt = $this->pdo->prepare('SELECT * FROM reweighting_incidents WHERE order_id = :o ORDER BY id DESC');
        $stmt->execute(['o' => $orderId]);
        return $stmt->fetchAll();
    }

    public function close(int $incidentId, string $status): bool {
        $stmt = $this->pdo->prepare("UPDATE reweighting_incidents SET status = :s, resolved_at = NOW() WHERE id = :id AND status = 'Awaiting Payment'");
        $stmt->execute(['s' => $status, 'id' => $incidentId]);
        return $stmt->rowCount() === 1;
    }
}
