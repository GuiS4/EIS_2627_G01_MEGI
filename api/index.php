<?php
declare(strict_types=1);

// Front controller: every /api/... request enters here (see .htaccess), is routed and answered with JSON.
require __DIR__ . '/src/bootstrap.php';

use CourierFlow\Container;
use CourierFlow\Controllers\AuthController;
use CourierFlow\Controllers\CoreApiController;
use CourierFlow\Controllers\LogisticsController;
use CourierFlow\Controllers\PaymentController;
use CourierFlow\Controllers\PlatformController;
use CourierFlow\Database;
use CourierFlow\Http\Request;
use CourierFlow\Http\Response;
use CourierFlow\Http\Router;
use CourierFlow\Support\LogisticsException;

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

try {
    $container = new Container(Database::connection());
    $router = new Router();
    (new AuthController($container))->register($router);
    (new CoreApiController($container))->register($router);
    (new LogisticsController($container))->register($router);
    (new PlatformController($container))->register($router);
    (new PaymentController($container))->register($router);
    $router->dispatch(Request::fromGlobals());
} catch (LogisticsException $e) {
    Response::error($e->getMessage(), $e->status(), $e->details());
} catch (InvalidArgumentException $e) {
    Response::error($e->getMessage(), 422);
} catch (Throwable $e) {
    error_log('[CourierFlow API] ' . $e);
    Response::error('Internal server error', 500);
}
