<?php
declare(strict_types=1);
namespace CourierFlow\Services;

use CourierFlow\Repositories\ProductRepository;
use CourierFlow\Support\LogisticsException;

/** Client product catalogue: products are selected when creating an order (weight and volume add up). */
final class ProductService {
    public const CATEGORIES = ['electronics', 'clothing', 'documents', 'books', 'other'];

    public function __construct(private ProductRepository $products) {}

    public function listForClient(int $clientId): array {
        return array_map([self::class, 'view'], $this->products->findByClient($clientId));
    }

    public function create(int $clientId, array $in): array {
        $description = trim((string)($in['description'] ?? ''));
        $category = (string)($in['category'] ?? '');
        $weight = $in['weight_kg'] ?? null;
        $volume = $in['volume_m3'] ?? null;
        if ($description === '' || mb_strlen($description) > 80) throw LogisticsException::invalid('Description is required (max 80 characters)');
        if (!in_array($category, self::CATEGORIES, true)) throw LogisticsException::invalid('Select a valid category');
        if (!is_numeric($weight) || (float)$weight <= 0 || (float)$weight > 5000) throw LogisticsException::invalid('Weight must be between 0 and 5000 kg');
        if (!is_numeric($volume) || (float)$volume <= 0 || (float)$volume > 30) throw LogisticsException::invalid('Volume must be between 0 and 30 m³');
        $id = $this->products->create($clientId, $description, $category, round((float)$weight, 3), round((float)$volume, 5));
        foreach ($this->products->findByClient($clientId) as $p) if ((int)$p['id'] === $id) return self::view($p);
        throw LogisticsException::notFound('Product');
    }

    public function delete(int $clientId, int $productId): array {
        if ($this->products->isUsedInOrder($productId)) {
            throw LogisticsException::conflict('This product is part of an order and cannot be removed');
        }
        if (!$this->products->delete($clientId, $productId)) throw LogisticsException::notFound('Product');
        return ['deleted' => true];
    }

    public static function view(array $p): array {
        return ['id' => (int)$p['id'], 'description' => $p['description'], 'category' => $p['category'],
            'weight_kg' => (float)$p['weight_kg'], 'volume_m3' => (float)$p['volume_m3']];
    }
}
