<?php
declare(strict_types=1);
namespace CourierFlow\Services;

use CourierFlow\Repositories\StatsRepository;

final class StatsService {
    public function __construct(private StatsRepository $stats) {}

    /** Visible without login (Sprint 2 spec, section 3). */
    public function publicStats(): array {
        return [
            'routes_completed_today' => $this->stats->routesCompletedToday(),
            'couriers' => $this->stats->approvedCouriers(),
            'vehicles_by_type' => array_map(fn($r) => ['type' => $r['type'], 'total' => (int)$r['total']], $this->stats->vehiclesByType()),
        ];
    }

    /** Logistics KPIs for the staff/admin dashboard. */
    public function logisticsStats(): array {
        $byStatus = array_map('intval', $this->stats->ordersByStatus());
        foreach (['Pending', 'Initiated', 'In Progress', 'RTO Hold', 'Completed', 'Cancelled'] as $s) $byStatus[$s] ??= 0;
        $paid = $this->stats->paidOrders();
        $rto = $this->stats->ordersWithRtoIncident();
        return [
            'orders_by_status' => $byStatus,
            'orders_in_transit' => $byStatus['Initiated'] + $byStatus['In Progress'],
            'active_couriers' => $this->stats->approvedCouriers(),
            'couriers_on_route' => $this->stats->couriersOnRoute(),
            'vehicles_by_type' => array_map(fn($r) => ['type' => $r['type'], 'total' => (int)$r['total']], $this->stats->vehiclesByType()),
            'rto_incidents' => $rto,
            'rto_rate_pct' => $paid > 0 ? round($rto / $paid * 100, 1) : 0.0,
            'average_delivery_minutes' => $this->stats->averageDeliveryMinutes(),
            'revenue_by_month' => array_map(fn($r) => ['month' => $r['month'], 'revenue' => (float)$r['revenue']], $this->stats->revenueByMonth()),
        ];
    }
}
