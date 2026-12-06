<?php
declare(strict_types=1);
namespace CourierFlow\Repositories;

use PDO;

// Client product catalogue and the products attached to each order (order_products).
final class ProductRepository {
    public function __construct(private PDO $pdo) {}

    public function findByClient(int $clientId): array {
        $stmt = $this->pdo->prepare('SELECT * FROM products WHERE client_id = :c ORDER BY id DESC');
        $stmt->execute(['c' => $clientId]);
        return $stmt->fetchAll();
    }

    /** Only the given client's products (others are silently ignored, the BLL compares the counts). */
    public function findManyForClient(int $clientId, array $ids): array {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) return [];
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare("SELECT * FROM products WHERE client_id = ? AND id IN ($marks)");
        $stmt->execute([$clientId, ...$ids]);
        return $stmt->fetchAll();
    }

    public function create(int $clientId, string $description, string $category, float $weightKg, float $volumeM3): int {
        $stmt = $this->pdo->prepare('INSERT INTO products (client_id, description, category, weight_kg, volume_m3) VALUES (:c, :d, :cat, :w, :v)');
        $stmt->execute(['c' => $clientId, 'd' => $description, 'cat' => $category, 'w' => $weightKg, 'v' => $volumeM3]);
        return (int)$this->pdo->lastInsertId();
    }

    public function isUsedInOrder(int $productId): bool {
        $stmt = $this->pdo->prepare('SELECT 1 FROM order_products WHERE product_id = :p LIMIT 1');
        $stmt->execute(['p' => $productId]);
        return (bool)$stmt->fetchColumn();
    }

    public function delete(int $clientId, int $productId): bool {
        $stmt = $this->pdo->prepare('DELETE FROM products WHERE id = :id AND client_id = :c');
        $stmt->execute(['id' => $productId, 'c' => $clientId]);
        return $stmt->rowCount() === 1;
    }

    public function attachToOrder(int $orderId, int $productId, int $quantity = 1): void {
        $stmt = $this->pdo->prepare('INSERT INTO order_products (order_id, product_id, quantity) VALUES (:o, :p, :q)');
        $stmt->execute(['o' => $orderId, 'p' => $productId, 'q' => $quantity]);
    }

    /** @return array<int, list<array>> products grouped by order id */
    public function findForOrders(array $orderIds): array {
        $ids = array_values(array_unique(array_map('intval', $orderIds)));
        if (!$ids) return [];
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare("SELECT op.order_id, op.quantity, p.id, p.description, p.category, p.weight_kg, p.volume_m3
            FROM order_products op JOIN products p ON p.id = op.product_id WHERE op.order_id IN ($marks) ORDER BY p.id");
        $stmt->execute($ids);
        $byOrder = [];
        foreach ($stmt->fetchAll() as $row) $byOrder[(int)$row['order_id']][] = $row;
        return $byOrder;
    }
}
