<?php
declare(strict_types=1);
namespace CourierFlow\Controllers;

use CourierFlow\Container;
use CourierFlow\Http\Request;
use CourierFlow\Http\Router;

/**
 * REST endpoints of the logistics engine. Each handler only: checks who is logged in,
 * reads the input and calls one service method (the business rules live in the services).
 */
final class LogisticsController {
    public function __construct(private Container $c) {}

    public function register(Router $r): void {
        $auth = $this->c->auth();

        // ---- Pricing (section 5) -------------------------------------------------------
        $r->add('GET', '/pricing', fn() => $this->c->pricing()->settings());
        $r->add('POST', '/pricing/quote', fn(Request $q) => $this->c->orders()->quote($q->body(), $auth->user()['id'] ?? null));
        $r->add('PUT', '/admin/pricing', function (Request $q) use ($auth) {
            $admin = $auth->require('admin');
            $b = $q->body();
            return $this->c->pricing()->updateSettings($admin['id'], $b['base_fee'] ?? null, $b['rate_per_km'] ?? null, $b['rate_per_kg'] ?? null);
        });

        // ---- Client orders ---------------------------------------------------------------
        $r->add('POST', '/orders', fn(Request $q) => $this->c->orders()->create($auth->require('client')['id'], $q->body()));
        $r->add('GET', '/orders', fn() => $this->c->orders()->listForClient($auth->require('client')['id']));
        $r->add('GET', '/orders/{id}', fn(Request $q) => $this->c->orders()->detail($auth->require(), $q->int('id')));
        $r->add('POST', '/orders/{id}/demo-pay', fn(Request $q) => $this->c->orders()->demoPay($auth->require('client')['id'], $q->int('id')));

        // ---- WP3 dispatch queue ------------------------------------------------------------
        $r->add('GET', '/courier/proposals', fn() => $this->c->dispatch()->proposalsForCourier($auth->require('courier')['id']));
        $r->add('POST', '/proposals/{id}/accept', fn(Request $q) => $this->c->dispatch()->accept($auth->require('courier')['id'], $q->int('id')));
        $r->add('POST', '/proposals/{id}/decline', fn(Request $q) => $this->c->dispatch()->decline($auth->require('courier')['id'], $q->int('id')));
        $r->add('POST', '/dispatch/run', function () use ($auth) { $auth->require('staff', 'admin'); return $this->c->dispatch()->sweep(); });

        // ---- WP2 route pooling -----------------------------------------------------------
        $r->add('GET', '/courier/pool', fn() => $this->c->routes()->poolCandidates($auth->require('courier')['id']));
        $r->add('POST', '/routes/preview', function (Request $q) use ($auth) {
            $b = $q->body();
            return $this->c->routes()->preview($auth->require('courier')['id'], (int)($b['vehicle_id'] ?? 0), self::ids($b['order_ids'] ?? []));
        });
        $r->add('POST', '/routes', function (Request $q) use ($auth) {
            $b = $q->body();
            return $this->c->routes()->create($auth->require('courier')['id'], (int)($b['vehicle_id'] ?? 0), self::ids($b['order_ids'] ?? []));
        });
        $r->add('GET', '/routes', fn() => $this->c->routes()->listForCourier($auth->require('courier')['id']));
        $r->add('GET', '/routes/{id}', fn(Request $q) => $this->c->routes()->detail($auth->require('courier', 'staff', 'admin'), $q->int('id')));
        $r->add('POST', '/routes/{id}/start', fn(Request $q) => $this->c->routes()->start($auth->require('courier')['id'], $q->int('id')));
        $r->add('POST', '/routes/{id}/cancel', fn(Request $q) => $this->c->routes()->cancel($auth->require('courier')['id'], $q->int('id')));
        $r->add('POST', '/routes/{id}/stops/{stop}/complete', fn(Request $q) => $this->c->routes()->completeStop(
            $auth->require('courier')['id'], $q->int('id'), $q->int('stop'), $q->body()['signature'] ?? null));

        // ---- WP4 re-weighting / RTO ------------------------------------------------------
        $r->add('POST', '/orders/{id}/reweigh', fn(Request $q) => $this->c->reweigh()->reweigh(
            $auth->require('courier')['id'], $q->int('id'), $q->body()['measured_weight_kg'] ?? null));
        $r->add('POST', '/orders/{id}/rto/demo-pay', fn(Request $q) => $this->c->reweigh()->demoSettle(
            $auth->require('client')['id'], $q->int('id'), (string)($q->body()['resolution'] ?? 'deliver')));

        // ---- Statistics ------------------------------------------------------------------
        $r->add('GET', '/stats/public', fn() => $this->c->stats()->publicStats());
        $r->add('GET', '/stats/logistics', function () use ($auth) { $auth->require('staff', 'admin'); return $this->c->stats()->logisticsStats(); });
    }

    private static function ids(mixed $list): array {
        if (!is_array($list)) return [];
        return array_values(array_filter(array_map('intval', $list), fn($id) => $id > 0));
    }
}
