<?php
declare(strict_types=1);
namespace CourierFlow\Services;

use CourierFlow\Payments\MockGatewayClient;
use CourierFlow\Repositories\OrderRepository;
use CourierFlow\Repositories\PaymentRepository;
use CourierFlow\Repositories\ReweightingRepository;
use CourierFlow\Support\LogisticsException;
use CourierFlow\Support\Transaction;
use PDO;

/**
 * WP1 - Virtual Payment through the MockGateway API.
 *
 * Two kinds of payment use the same flow:
 *   - 'Initial':    the order price. Only paid orders are offered to couriers (WP3).
 *   - 'Adjustment': the extra fee of an order on 'RTO Hold' after re-weighting (WP4).
 *
 * Flow:
 *   1. start…Payment(): create a 'Pending' payment row, ask MockGateway for a checkout page,
 *                       remember the gateway's payment id, return the checkout URL.
 *   2. The client pays on the MockGateway page and is sent back to client.html?payment_intent=…
 *   3. confirm():       ask MockGateway for the REAL result (never trust the URL) and then
 *                       - Initial + Succeeded:    order 'Paid' and offered to the nearest courier
 *                       - Adjustment + Succeeded: ReweighService::settle() releases or returns the parcel
 *                       - Failed:                 payment 'Failed', the client can try again
 */
final class PaymentService {
    private const CURRENCY = 'EUR';

    public function __construct(
        private PDO $pdo,
        private OrderRepository $orders,
        private PaymentRepository $payments,
        private ReweightingRepository $incidents,
        private MockGatewayClient $gateway,
        private DispatchService $dispatch,
        private ReweighService $reweigh,
    ) {}

    /** Client pays the order price. Returns the MockGateway checkout URL. */
    public function startOrderPayment(int $clientId, int $orderId, string $returnUrl): array {
        $order = $this->ownOrder($clientId, $orderId);
        if ($order['payment_status'] === 'Paid') throw LogisticsException::conflict('Order is already paid');
        if ($order['status'] !== 'Pending') throw LogisticsException::conflict('This order can no longer be paid');

        $amount = number_format((float)$order['total_price'], 2, '.', '');
        $url = $this->startCheckout($orderId, $amount, 'Initial', $returnUrl, "CourierFlow order #$orderId");
        $this->orders->setPaymentStatus($orderId, 'Pending');
        return ['payment_url' => $url];
    }

    /**
     * Client pays the re-weighting fee of an order on RTO hold (WP4).
     * @param string $resolution 'deliver' (continue the delivery) or 'return' (back to the origin)
     */
    public function startRtoPayment(int $clientId, int $orderId, string $resolution, string $returnUrl): array {
        if (!in_array($resolution, ['deliver', 'return'], true)) throw LogisticsException::invalid("resolution must be 'deliver' or 'return'");
        $order = $this->ownOrder($clientId, $orderId);
        $incident = $this->incidents->findOpenForOrder($orderId);
        if ($order['status'] !== 'RTO Hold' || !$incident) throw LogisticsException::conflict('This order has no outstanding RTO fee');

        $amount = number_format((float)$incident['additional_fee'], 2, '.', '');
        $url = $this->startCheckout($orderId, $amount, 'Adjustment', $returnUrl, "CourierFlow order #$orderId - re-weighting fee", $resolution);
        return ['payment_url' => $url];
    }

    /**
     * Called when the client comes back from MockGateway.
     * @param string|null $redirectStatus redirect_status from the URL - only used to detect a FAILURE
     *        (a fake "failed" can only let the client try again; success always comes from MockGateway)
     */
    public function confirm(int $clientId, string $gatewayPaymentId, ?string $redirectStatus = null): array {
        $payment = $this->payments->findByGatewayReference($gatewayPaymentId);
        if (!$payment) throw LogisticsException::notFound('Payment');
        $orderId = (int)$payment['order_id'];
        $this->ownOrder($clientId, $orderId);
        $result = ['order_id' => $orderId, 'kind' => $payment['payment_kind'], 'amount' => (float)$payment['amount']];

        // Already handled (e.g. the page was reloaded): report the stored result.
        if ($payment['status'] !== 'Pending') return $result + ['status' => $payment['status']];

        $status = $this->gateway->fetchStatus($gatewayPaymentId);
        if ($status === 'Pending' && MockGatewayClient::normalizeStatus((string)$redirectStatus) === 'Failed') $status = 'Failed';
        if ($status === 'Pending') return $result + ['status' => 'Pending'];

        if ($status === 'Failed') {
            Transaction::run($this->pdo, function () use ($payment, $orderId) {
                $this->payments->finalize((int)$payment['id'], 'Failed', $payment['gateway_reference']);
                $order = $this->orders->findByIdForUpdate($orderId);
                // A failed retry must never overwrite an order that is already paid.
                if ($payment['payment_kind'] === 'Initial' && $order['payment_status'] !== 'Paid') {
                    $this->orders->setPaymentStatus($orderId, 'Failed');
                }
            });
            return $result + ['status' => 'Failed'];
        }

        if ($payment['payment_kind'] === 'Adjustment') {
            $resolution = $_SESSION['rto_resolution'][$gatewayPaymentId] ?? 'deliver';
            unset($_SESSION['rto_resolution'][$gatewayPaymentId]);
            $this->reweigh->settle($clientId, $orderId, $resolution, $gatewayPaymentId, (int)$payment['id']);
            return $result + ['status' => 'Succeeded', 'resolution' => $resolution];
        }

        // Initial payment succeeded: payment row + order change together, then offer it to a courier (WP3).
        Transaction::run($this->pdo, function () use ($payment, $orderId, $gatewayPaymentId) {
            $this->payments->finalize((int)$payment['id'], 'Succeeded', $gatewayPaymentId);
            $this->orders->setPaymentStatus($orderId, 'Paid');
        });
        $proposal = $this->dispatch->dispatchOrder($orderId);
        return $result + ['status' => 'Succeeded', 'dispatched' => $proposal !== null];
    }

    /** All payment attempts of one order (owner only). */
    public function listForOrder(int $clientId, int $orderId): array {
        $this->ownOrder($clientId, $orderId);
        return array_map(fn($p) => [
            'id' => (int)$p['id'], 'kind' => $p['payment_kind'], 'amount' => (float)$p['amount'],
            'status' => $p['status'], 'created_at' => $p['created_at'],
        ], $this->payments->findByOrder($orderId));
    }

    /** Offline fallback for the demo: payment-simulator.html stores the chosen outcome here. */
    public function simulate(string $gatewayPaymentId, string $outcome): array {
        if (!preg_match('/^SIM_[a-f0-9]{16}$/', $gatewayPaymentId)) throw LogisticsException::invalid('Invalid simulated payment');
        $_SESSION['simulated_payments'][$gatewayPaymentId] = $outcome === 'succeeded' ? 'succeeded' : 'failed';
        return ['stored' => true];
    }

    private function startCheckout(int $orderId, string $amount, string $kind, string $returnUrl, string $description, ?string $resolution = null): string {
        $paymentId = $this->payments->createPending($orderId, $amount, $kind);
        try {
            $checkout = $this->gateway->createPayment((int)round((float)$amount * 100), self::CURRENCY, $returnUrl, $description);
        } catch (\Throwable $e) {
            $this->payments->finalize($paymentId, 'Failed', null);
            throw $e;
        }
        $this->payments->attachGatewayReference($paymentId, $checkout['id']);
        if ($resolution !== null) $_SESSION['rto_resolution'][$checkout['id']] = $resolution;
        return $checkout['url'];
    }

    private function ownOrder(int $clientId, int $orderId): array {
        $order = $this->orders->findById($orderId);
        if (!$order || (int)$order['client_id'] !== $clientId) throw LogisticsException::notFound('Order');
        return $order;
    }
}
