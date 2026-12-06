<?php
declare(strict_types=1);
namespace CourierFlow\Services;

use CourierFlow\Repositories\PricingRepository;
use CourierFlow\Support\LogisticsException;

/**
 * Courier order pricing model (Sprint 2 spec, section 5):
 *
 *   Price = Fee_base + (Distance_km x Rate_km) + (MAX(W_actual, Volume_m3 x 200) x Rate_kg)
 *
 * The three rates (and the volumetric factor 200) live in the pricing_settings table, so the admin can change them.
 */
final class PricingService {
    public function __construct(private PricingRepository $settings) {}

    public function settings(): array {
        $s = $this->settings->current();
        return [
            'base_fee' => (float)$s['base_fee'],
            'rate_per_km' => (float)$s['rate_per_km'],
            'rate_per_kg' => (float)$s['rate_per_kg'],
            'volumetric_factor' => (float)$s['volumetric_factor'],
        ];
    }

    /** Pure calculation, with every step returned so the UI (and the oral defence) can show it. */
    public static function calculate(array $settings, float $distanceKm, float $weightKg, float $volumeM3): array {
        if ($distanceKm < 0 || $weightKg <= 0 || $volumeM3 <= 0) {
            throw LogisticsException::invalid('Distance must be >= 0, weight and volume must be > 0');
        }
        $volumetricWeight = $volumeM3 * $settings['volumetric_factor'];          // Step 1
        $chargeableWeight = max($weightKg, $volumetricWeight);                   // Step 2
        $distanceFee = $distanceKm * $settings['rate_per_km'];                   // Step 3
        $weightFee = $chargeableWeight * $settings['rate_per_kg'];               // Step 4
        $total = $settings['base_fee'] + $distanceFee + $weightFee;              // Step 5
        return [
            'distance_km' => round($distanceKm, 3),
            'actual_weight_kg' => round($weightKg, 3),
            'volume_m3' => round($volumeM3, 5),
            'volumetric_weight_kg' => round($volumetricWeight, 3),
            'chargeable_weight_kg' => round($chargeableWeight, 3),
            'base_fee' => round($settings['base_fee'], 2),
            'distance_fee' => round($distanceFee, 2),
            'weight_fee' => round($weightFee, 2),
            'total_price' => round($total, 2),
        ];
    }

    public function quote(float $distanceKm, float $weightKg, float $volumeM3): array {
        return self::calculate($this->settings(), $distanceKm, $weightKg, $volumeM3);
    }

    public function updateSettings(int $adminId, mixed $baseFee, mixed $ratePerKm, mixed $ratePerKg): array {
        foreach (['base_fee' => $baseFee, 'rate_per_km' => $ratePerKm, 'rate_per_kg' => $ratePerKg] as $name => $value) {
            if (!is_numeric($value) || (float)$value < 0 || (float)$value > 1000) {
                throw LogisticsException::invalid("$name must be a number between 0 and 1000");
            }
        }
        $this->settings->update((float)$baseFee, (float)$ratePerKm, (float)$ratePerKg, $adminId);
        return $this->settings();
    }
}
