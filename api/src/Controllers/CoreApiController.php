<?php
declare(strict_types=1);
namespace CourierFlow\Controllers;

use CourierFlow\Container;
use CourierFlow\Http\Request;
use CourierFlow\Http\Router;

/**
 * Core REST API endpoints (Part 2): full CRUD for vehicles and users, plus order update/delete.
 */
final class CoreApiController {
    public function __construct(private Container $c) {}

    public function register(Router $r): void {
        $auth = $this->c->auth();

        // ---- Vehicle types & Vehicles CRUD ---------------------------------------------
        $r->add('GET', '/vehicle-types', function () use ($auth) {
            $auth->require();
            return $this->c->vehicles()->listTypes();
        });
        $r->add('GET', '/vehicles', function () use ($auth) {
            $auth->require('courier', 'staff', 'admin');
            return $this->c->vehicles()->listAll();
        });
        $r->add('GET', '/vehicles/{id}', function (Request $q) use ($auth) {
            $auth->require('courier', 'staff', 'admin');
            return $this->c->vehicles()->get($q->int('id'));
        });
        $r->add('POST', '/vehicles', fn(Request $q) => $this->c->vehicles()->create($auth->require('courier', 'staff', 'admin'), $q->body()));
        $r->add('PUT', '/vehicles/{id}', fn(Request $q) => $this->c->vehicles()->update($auth->require('courier', 'staff', 'admin'), $q->int('id'), $q->body()));
        $r->add('POST', '/vehicles/{id}/approve', fn(Request $q) => $this->c->vehicles()->setApproval($auth->require('staff', 'admin'), $q->int('id'), 'Approved'));
        $r->add('POST', '/vehicles/{id}/reject', fn(Request $q) => $this->c->vehicles()->setApproval($auth->require('staff', 'admin'), $q->int('id'), 'Rejected'));
        $r->add('DELETE', '/vehicles/{id}', fn(Request $q) => $this->c->vehicles()->delete($auth->require('courier', 'staff', 'admin'), $q->int('id')));

        // ---- Users CRUD & Role/Approval Governance -------------------------------------
        $r->add('GET', '/users', fn(Request $q) => $this->c->users()->list($auth->require('staff', 'admin'), $q->query('role')));
        $r->add('GET', '/users/{id}', fn(Request $q) => $this->c->users()->get($auth->require(), $q->int('id')));
        $r->add('POST', '/users', fn(Request $q) => $this->c->users()->create($auth->require('staff', 'admin'), $q->body()));
        $r->add('PUT', '/users/{id}', fn(Request $q) => $this->c->users()->update($auth->require('staff', 'admin'), $q->int('id'), $q->body()));
        $r->add('POST', '/users/{id}/approve', fn(Request $q) => $this->c->users()->setApproval($auth->require('staff', 'admin'), $q->int('id'), 'Approved'));
        $r->add('POST', '/users/{id}/reject', fn(Request $q) => $this->c->users()->setApproval($auth->require('staff', 'admin'), $q->int('id'), 'Rejected'));
        $r->add('DELETE', '/users/{id}', fn(Request $q) => $this->c->users()->delete($auth->require('staff', 'admin'), $q->int('id')));

        // ---- Orders CRUD completion (Update / Delete unpaid Pending + Staff overview) --
        $r->add('PUT', '/orders/{id}', fn(Request $q) => $this->c->orders()->update($auth->require('client', 'admin'), $q->int('id'), $q->body()));
        $r->add('DELETE', '/orders/{id}', fn(Request $q) => $this->c->orders()->delete($auth->require('client', 'admin'), $q->int('id')));
        $r->add('GET', '/staff/orders', function () use ($auth) {
            $auth->require('staff', 'admin');
            return $this->c->orders()->listAll();
        });
    }
}
