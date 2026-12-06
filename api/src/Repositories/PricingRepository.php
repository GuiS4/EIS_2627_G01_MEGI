<?php
declare(strict_types=1);
namespace CourierFlow\Repositories;

use PDO;

final class PricingRepository {
    public function __construct(private PDO $pdo) {}

    public function current(): array {
        $row = $this->pdo->query('SELECT base_fee, rate_per_km, rate_per_kg, volumetric_factor, updated_by FROM pricing_settings WHERE id = 1')->fetch();
        if (!$row) throw new \RuntimeException('pricing_settings row id=1 is missing (run database/schema.sql)');
        return $row;
    }

    public function update(float $baseFee, float $ratePerKm, float $ratePerKg, int $adminId): void {
        $stmt = $this->pdo->prepare('UPDATE pricing_settings SET base_fee = :base, rate_per_km = :km, rate_per_kg = :kg, updated_by = :admin WHERE id = 1');
        $stmt->execute(['base' => $baseFee, 'km' => $ratePerKm, 'kg' => $ratePerKg, 'admin' => $adminId]);
    }
}
