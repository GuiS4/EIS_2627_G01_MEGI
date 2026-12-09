<?php
declare(strict_types=1);
namespace CourierFlow\Services;

use CourierFlow\Config;
use CourierFlow\Repositories\OrderRepository;
use CourierFlow\Repositories\PaymentRepository;
use CourierFlow\Repositories\ReweightingRepository;
use CourierFlow\Support\LogisticsException;
use CourierFlow\Support\Transaction;
use PDO;

/**
 * WP4 - Re-Weighting & Return to Origin (RTO).
 *
 * 1. At pickup (order 'Initiated' or 'In Progress') the courier submits the measured weight.
 * 2. If measured > declared, the price is recalculated with the real weight and the order goes to 'RTO Hold':
 *      weight adjustment   = new price - price already paid
 *      distance adjustment = distance(origin -> destination) x Rate_km
 *      amount due          = weight adjustment + distance adjustment
 *    The courier must halt that delivery (RouteService refuses its stops while on hold).
 * 3. The client sees the explanation and pays. They choose to have the parcel delivered (order resumes)
 *    or returned to the origin (order ends as 'Cancelled', incident 'Returned').
 */
final class ReweighService {
    public function __construct(
        private PDO $pdo,
        private OrderRepository $orders,
        private ReweightingRepository $incidents,
        private PaymentRepository $payments,
        private PricingService $pricing,
        private RouteService $routes,
    ) {}

    public function reweigh(int $courierId, int $orderId, mixed $measuredKg): array {
        if (!is_numeric($measuredKg) || (float)$measuredKg <= 0 || (float)$measuredKg > 5000) {
            throw LogisticsException::invalid('measured_weight_kg must be a number between 0 and 5000');
        }
        $measured = round((float)$measuredKg, 3);
        return Transaction::run($this->pdo, function () use ($courierId, $orderId, $measured) {
            $order = $this->orders->findByIdForUpdate($orderId);
            if (!$order || (int)$order['courier_id'] !== $courierId) throw LogisticsException::notFound('Order');
            if (!in_array($order['status'], ['Initiated', 'In Progress'], true)) {
                throw LogisticsException::conflict('Weight can only be checked while the order is Initiated or In Progress');
            }
            $this->orders->setActualWeight($orderId, $measured);
            $declared = (float)$order['declared_weight_kg'];
            if ($measured <= $declared) {
                return ['rto' => false, 'message' => 'Weight OK, continue the delivery', 'order' => OrderService::publicView($this->orders->findById($orderId))];
            }

            $settings = $this->pricing->settings();
            $newPrice = PricingService::calculate($settings, (float)$order['distance_km'], $measured, (float)$order['volume_m3']);
            $weightAdjustment = max(0.0, round($newPrice['total_price'] - (float)$order['total_price'], 2));
            $distanceAdjustment = round((float)$order['distance_km'] * $settings['rate_per_km'], 2);
            $amountDue = round($weightAdjustment + $distanceAdjustment, 2);

            $incidentId = $this->incidents->create([
                'order_id' => $orderId, 'reported_by' => $courierId,
                'declared_weight_kg' => $declared, 'measured_weight_kg' => $measured,
                'additional_fee' => $amountDue, 'weight_adjustment' => $weightAdjustment,
                'distance_adjustment' => $distanceAdjustment, 'resume_status' => $order['status'],
            ]);
            $this->orders->putOnRtoHold($orderId, $amountDue);
            $incident = $this->incidents->findOpenForOrder($orderId);
            return [
                'rto' => true,
                'message' => 'Weight discrepancy: halt this delivery. The order is on RTO hold until the client pays.',
                'incident_id' => $incidentId,
                'explanation' => self::explain($incident),
                'recalculated_price' => $newPrice,
                'order' => OrderService::publicView($this->orders->findById($orderId)),
            ];
        });
    }

    /**
     * Settles the RTO balance. To be called by the payment module (WP1) once MockGateway confirms
     * the payment, with the gateway's reference.
     * @param string $resolution 'deliver' (continue to destination) or 'return' (send back to origin)
     * @param int|null $pendingPaymentId the 'Adjustment' payment row PaymentService created when the
     *        MockGateway checkout started (null = create one here, e.g. for the demo stand-in)
     */
    public function settle(int $clientId, int $orderId, string $resolution, string $gatewayReference, ?int $pendingPaymentId = null): array {
        if (!in_array($resolution, ['deliver', 'return'], true)) throw LogisticsException::invalid("resolution must be 'deliver' or 'return'");
        return Transaction::run($this->pdo, function () use ($clientId, $orderId, $resolution, $gatewayReference, $pendingPaymentId) {
            $order = $this->orders->findByIdForUpdate($orderId);
            if (!$order || (int)$order['client_id'] !== $clientId) throw LogisticsException::notFound('Order');
            $incident = $this->incidents->findOpenForOrder($orderId, true);
            if ($order['status'] !== 'RTO Hold' || !$incident) throw LogisticsException::conflict('This order has no outstanding RTO fee');

            $amount = number_format((float)$incident['additional_fee'], 2, '.', '');
            $paymentId = $pendingPaymentId ?? $this->payments->createPending($orderId, $amount, 'Adjustment');
            $this->payments->finalize($paymentId, 'Succeeded', $gatewayReference);

            $newTotal = round((float)$order['total_price'] + (float)$incident['additional_fee'], 2);
            if ($resolution === 'deliver') {
                $this->incidents->close((int)$incident['id'], 'Resolved');
                $this->orders->releaseFromRtoHold($orderId, $incident['resume_status'], $newTotal);
            } else {
                $this->incidents->close((int)$incident['id'], 'Returned');
                $this->orders->releaseFromRtoHold($orderId, 'Cancelled', $newTotal);
                if ($order['route_id'] !== null) $this->routes->completeRouteIfFinished((int)$order['route_id']);
            }
            return ['settled' => true, 'resolution' => $resolution, 'amount_paid' => (float)$amount,
                    'order' => OrderService::publicView($this->orders->findById($orderId))];
        });
    }

    /** STAND-IN for MockGateway (WP1): settles with a fake reference so the RTO flow can be demonstrated. */
    public function demoSettle(int $clientId, int $orderId, string $resolution): array {
        if (!Config::demoPaymentsEnabled()) throw LogisticsException::forbidden('Demo payments are disabled');
        return $this->settle($clientId, $orderId, $resolution, 'DEMO-RTO-' . bin2hex(random_bytes(6)));
    }

    /** Human-readable reason shown to the client while the order is on hold. */
    public static function explain(array $incident): array {
        $declared = (float)$incident['declared_weight_kg'];
        $measured = (float)$incident['measured_weight_kg'];
        return [
            'incident_id' => (int)$incident['id'],
            'status' => $incident['status'],
            'declared_weight_kg' => $declared,
            'measured_weight_kg' => $measured,
            'weight_adjustment' => (float)$incident['weight_adjustment'],
            'distance_adjustment' => (float)$incident['distance_adjustment'],
            'amount_due' => (float)$incident['additional_fee'],
            'message' => sprintf(
                'Your parcel was declared as %.2f kg but weighed %.2f kg at pickup. The shipment is on hold (Return to Origin). '
                . 'Please pay €%.2f (price difference €%.2f + distance adjustment €%.2f) to release it for delivery or for return to the origin.',
                $declared, $measured, (float)$incident['additional_fee'], (float)$incident['weight_adjustment'], (float)$incident['distance_adjustment']),
        ];
    }
}
