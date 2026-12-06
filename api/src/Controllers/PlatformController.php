<?php
declare(strict_types=1);
namespace CourierFlow\Controllers;

use CourierFlow\Container;
use CourierFlow\Http\Request;
use CourierFlow\Http\Router;
use CourierFlow\Support\LogisticsException;

/**
 * REST endpoints behind the Sprint 1 screens that used to keep their data in localStorage:
 * own profile, client products, courier order history and the admin panel (staff + overview).
 */
final class PlatformController {
    public function __construct(private Container $c) {}

    public function register(Router $r): void {
        $auth = $this->c->auth();
        $me = function () use ($auth): array {
            $user = $auth->user();
            if (!$user) throw new LogisticsException('Please log in first', 401);
            return $user;
        };

        // ---- Own profile (any logged-in user) ------------------------------------------
        $r->add('GET', '/me', fn() => $this->c->accounts()->me($me()['id']));
        $r->add('PUT', '/me', fn(Request $q) => $this->c->accounts()->updateMe($me()['id'], $q->body()));

        // ---- Client product catalogue --------------------------------------------------
        $r->add('GET', '/products', fn() => $this->c->products()->listForClient($auth->require('client')['id']));
        $r->add('POST', '/products', fn(Request $q) => $this->c->products()->create($auth->require('client')['id'], $q->body()));
        $r->add('DELETE', '/products/{id}', fn(Request $q) => $this->c->products()->delete($auth->require('client')['id'], $q->int('id')));

        // ---- Courier: every order they accepted (active work + delivery history) -------
        $r->add('GET', '/courier/orders', fn() => $this->c->orders()->listForCourier($auth->require('courier')['id']));

        // ---- Admin panel ---------------------------------------------------------------
        $r->add('GET', '/admin/overview', function () use ($auth) { $auth->require('admin'); return $this->c->admin()->overview(); });
        $r->add('GET', '/admin/staff', function () use ($auth) { $auth->require('admin'); return $this->c->admin()->listStaff(); });
        $r->add('POST', '/admin/staff', fn(Request $q) => $this->c->admin()->createStaff($auth->require('admin')['id'], $q->body()));
        $r->add('PUT', '/admin/staff/{id}', fn(Request $q) => $this->c->admin()->updateStaff($auth->require('admin')['id'], $q->int('id'), $q->body()));
        $r->add('POST', '/admin/staff/{id}/approve', fn(Request $q) => $this->c->admin()->setStaffApproval($auth->require('admin')['id'], $q->int('id'), 'Approved'));
        $r->add('POST', '/admin/staff/{id}/reject', fn(Request $q) => $this->c->admin()->setStaffApproval($auth->require('admin')['id'], $q->int('id'), 'Rejected'));
        $r->add('DELETE', '/admin/staff/{id}', function (Request $q) use ($auth) { $auth->require('admin'); return $this->c->admin()->deleteStaff($q->int('id')); });
    }
}
