<?php
declare(strict_types=1);
namespace CourierFlow\Controllers;

use CourierFlow\Container;
use CourierFlow\Http\Request;
use CourierFlow\Http\Router;

/**
 * REST endpoints for authentication and session management.
 */
final class AuthController {
    public function __construct(private Container $c) {}

    public function register(Router $r): void {
        $r->add('POST', '/auth/register', fn(Request $q) => $this->c->authService()->register($q->body()));
        $r->add('POST', '/auth/login', fn(Request $q) => $this->c->authService()->login($q->body()));
        $r->add('POST', '/auth/logout', fn() => $this->c->authService()->logout());
        $r->add('GET', '/auth/session', fn() => $this->c->authService()->session($this->c->auth()->user()));
    }
}
