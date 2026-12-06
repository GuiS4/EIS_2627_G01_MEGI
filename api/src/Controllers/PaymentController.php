<?php
declare(strict_types=1);
namespace CourierFlow\Controllers;

use CourierFlow\Container;
use CourierFlow\Http\Request;
use CourierFlow\Http\Router;

/**
 * REST endpoints of WP1 - Virtual Payment (MockGateway). Only clients, only for their own orders.
 *
 *   POST /orders/{id}/pay              -> {payment_url}   order price
 *   POST /orders/{id}/rto/pay          -> {payment_url}   re-weighting fee, body {"resolution": "deliver"|"return"}
 *   POST /payments/confirm             -> {status, ...}   body {"payment_intent": "...", "redirect_status": "..."}
 *   GET  /orders/{id}/payments         -> all payment attempts of the order
 *   POST /payments/simulate            -> offline fallback only (payment_mode = 'simulation')
 */
final class PaymentController {
    public function __construct(private Container $c) {}

    public function register(Router $r): void {
        $auth = $this->c->auth();

        $r->add('POST', '/orders/{id}/pay', fn(Request $q) => $this->c->payments()->startOrderPayment(
            $auth->require('client')['id'], $q->int('id'), self::returnUrl()));

        $r->add('POST', '/orders/{id}/rto/pay', fn(Request $q) => $this->c->payments()->startRtoPayment(
            $auth->require('client')['id'], $q->int('id'), (string)($q->body()['resolution'] ?? 'deliver'), self::returnUrl()));

        $r->add('POST', '/payments/confirm', function (Request $q) use ($auth) {
            $b = $q->body();
            return $this->c->payments()->confirm($auth->require('client')['id'],
                (string)($b['payment_intent'] ?? ''), isset($b['redirect_status']) ? (string)$b['redirect_status'] : null);
        });

        $r->add('GET', '/orders/{id}/payments', fn(Request $q) => $this->c->payments()->listForOrder($auth->require('client')['id'], $q->int('id')));

        $r->add('POST', '/payments/simulate', function (Request $q) use ($auth) {
            $auth->require('client');
            if (\CourierFlow\Config::paymentMode() !== 'simulation') throw \CourierFlow\Support\LogisticsException::forbidden('Simulation mode is off');
            $b = $q->body();
            return $this->c->payments()->simulate((string)($b['payment_intent'] ?? ''), (string)($b['outcome'] ?? ''));
        });
    }

    /** Where MockGateway sends the client back: client.html next to the api/ folder (works in any sub-folder). */
    private static function returnUrl(): string {
        $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $pos = strpos($uri, '/api/');
        $base = $pos === false ? '' : substr($uri, 0, $pos);
        return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $base . '/client.html';
    }
}
