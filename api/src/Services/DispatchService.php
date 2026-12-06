<?php
declare(strict_types=1);
namespace CourierFlow\Services;

use CourierFlow\Config;
use CourierFlow\Geo\Geo;
use CourierFlow\Repositories\DispatchProposalRepository;
use CourierFlow\Repositories\OrderRepository;
use CourierFlow\Repositories\UserRepository;
use CourierFlow\Support\LogisticsException;
use CourierFlow\Support\Transaction;
use PDO;

/**
 * WP3 - Dynamic Dispatch Queue & Proximity Allocation.
 *
 * 1. A paid order in status 'Pending' enters the queue.
 * 2. dispatchOrder() picks the nearest eligible courier to the pickup point
 *    (courier position = last drop-off, users.last_lat/last_lng) and creates a proposal valid for 60 s.
 * 3. The courier accepts (order becomes 'Initiated' and is theirs) or declines.
 * 4. Declined or expired proposals send the order to the next nearest courier.
 *
 * There is no background job: sweep() runs whenever a courier asks for proposals, which is enough
 * because couriers' pages poll every few seconds.
 */
final class DispatchService {
    public function __construct(
        private PDO $pdo,
        private OrderRepository $orders,
        private UserRepository $users,
        private DispatchProposalRepository $proposals,
    ) {}

    /** Expire overdue proposals and offer every waiting order to its next nearest courier. */
    public function sweep(): array {
        $expired = $this->proposals->expireOverdue();
        $created = [];
        foreach ($this->orders->findAwaitingDispatch() as $order) {
            $proposal = $this->dispatchOrder((int)$order['id']);
            if ($proposal) $created[] = $proposal;
        }
        return ['expired' => $expired, 'proposals_created' => count($created)];
    }

    /** Offer one order to the nearest eligible courier. Returns the proposal, or null if nobody is available. */
    public function dispatchOrder(int $orderId): ?array {
        return Transaction::run($this->pdo, function () use ($orderId) {
            $order = $this->orders->findByIdForUpdate($orderId);
            if (!$order || $order['payment_status'] !== 'Paid' || $order['status'] !== 'Pending' || $order['courier_id'] !== null) return null;
            if ($this->proposals->hasPendingForOrder($orderId)) return null;

            $ranking = $this->rankCouriers($order);
            if (!$ranking) return null;
            $nearest = $ranking[0];
            $proposalId = $this->proposals->create($orderId, $nearest['courier_id'], Config::proposalSeconds());
            return ['proposal_id' => $proposalId, 'order_id' => $orderId] + $nearest;
        });
    }

    /**
     * Eligible couriers sorted by straight-line distance from their last drop-off to the pickup.
     * Couriers with no drop-off yet (no position) go to the end of the list.
     */
    public function rankCouriers(array $order): array {
        $weight = (float)($order['actual_weight_kg'] ?? $order['declared_weight_kg']);
        $refused = $this->proposals->recentlyRefusedCourierIds((int)$order['id'], Config::declineCooldownMinutes());
        $ranking = [];
        foreach ($this->users->findDispatchableCouriers($weight, (float)$order['volume_m3']) as $courier) {
            if (in_array((int)$courier['id'], $refused, true)) continue;
            $distance = $courier['last_lat'] === null ? null : Geo::haversineKm(
                (float)$courier['last_lat'], (float)$courier['last_lng'], (float)$order['origin_lat'], (float)$order['origin_lng']);
            $ranking[] = ['courier_id' => (int)$courier['id'], 'courier_name' => $courier['name'], 'distance_to_pickup_km' => $distance === null ? null : round($distance, 2)];
        }
        usort($ranking, function ($a, $b) {
            if ($a['distance_to_pickup_km'] === null) return $b['distance_to_pickup_km'] === null ? $a['courier_id'] <=> $b['courier_id'] : 1;
            if ($b['distance_to_pickup_km'] === null) return -1;
            return $a['distance_to_pickup_km'] <=> $b['distance_to_pickup_km'];
        });
        return $ranking;
    }

    public function proposalsForCourier(int $courierId): array {
        $this->sweep();
        return array_map(fn($p) => [
            'proposal_id' => (int)$p['proposal_id'],
            'seconds_left' => (int)$p['seconds_left'],
            'expires_at' => $p['expires_at'],
            'order' => OrderService::publicView($p),
        ], $this->proposals->findPendingForCourier($courierId));
    }

    public function accept(int $courierId, int $proposalId): array {
        return Transaction::run($this->pdo, function () use ($courierId, $proposalId) {
            $proposal = $this->proposals->findById($proposalId);
            if (!$proposal || (int)$proposal['courier_id'] !== $courierId) throw LogisticsException::notFound('Proposal');
            if (!$this->proposals->respond($proposalId, $courierId, 'Accepted')) {
                throw LogisticsException::conflict('This proposal has expired or was already answered');
            }
            if (!$this->orders->assignCourier((int)$proposal['order_id'], $courierId)) {
                throw LogisticsException::conflict('This order is no longer available');
            }
            return OrderService::publicView($this->orders->findById((int)$proposal['order_id']));
        });
    }

    public function decline(int $courierId, int $proposalId): array {
        $orderId = Transaction::run($this->pdo, function () use ($courierId, $proposalId) {
            $proposal = $this->proposals->findById($proposalId);
            if (!$proposal || (int)$proposal['courier_id'] !== $courierId) throw LogisticsException::notFound('Proposal');
            if (!$this->proposals->respond($proposalId, $courierId, 'Declined')) {
                throw LogisticsException::conflict('This proposal has expired or was already answered');
            }
            return (int)$proposal['order_id'];
        });
        $next = $this->dispatchOrder($orderId); // immediately offer it to the next nearest courier
        return ['declined' => true, 'reassigned' => $next !== null];
    }
}
