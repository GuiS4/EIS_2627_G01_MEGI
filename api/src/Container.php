<?php
declare(strict_types=1);
namespace CourierFlow;

use CourierFlow\Geo\OsrmRouting;
use CourierFlow\Geo\RoutingProvider;
use CourierFlow\Http\Auth;
use CourierFlow\Repositories as R;
use CourierFlow\Services as S;
use PDO;

// Builds every object once and connects them (DAL -> BLL). Controllers ask the container for services.
final class Container {
    private array $made = [];

    public function __construct(private PDO $pdo, private ?RoutingProvider $routingOverride = null) {}

    private function once(string $key, callable $factory): mixed {
        return $this->made[$key] ??= $factory();
    }

    public function pdo(): PDO { return $this->pdo; }
    public function routing(): RoutingProvider { return $this->once('routing', fn() => $this->routingOverride ?? new OsrmRouting(Config::osrmUrl())); }

    // Data Access Layer
    public function orderRepo(): R\OrderRepository { return $this->once('orderRepo', fn() => new R\OrderRepository($this->pdo)); }
    public function routeRepo(): R\RouteRepository { return $this->once('routeRepo', fn() => new R\RouteRepository($this->pdo)); }
    public function userRepo(): R\UserRepository { return $this->once('userRepo', fn() => new R\UserRepository($this->pdo)); }
    public function vehicleRepo(): R\VehicleRepository { return $this->once('vehicleRepo', fn() => new R\VehicleRepository($this->pdo)); }
    public function paymentRepo(): R\PaymentRepository { return $this->once('paymentRepo', fn() => new R\PaymentRepository($this->pdo)); }
    public function pricingRepo(): R\PricingRepository { return $this->once('pricingRepo', fn() => new R\PricingRepository($this->pdo)); }
    public function proposalRepo(): R\DispatchProposalRepository { return $this->once('proposalRepo', fn() => new R\DispatchProposalRepository($this->pdo)); }
    public function incidentRepo(): R\ReweightingRepository { return $this->once('incidentRepo', fn() => new R\ReweightingRepository($this->pdo)); }
    public function productRepo(): R\ProductRepository { return $this->once('productRepo', fn() => new R\ProductRepository($this->pdo)); }
    public function statsRepo(): R\StatsRepository { return $this->once('statsRepo', fn() => new R\StatsRepository($this->pdo)); }

    // Business Logic Layer
    public function auth(): Auth { return $this->once('auth', fn() => new Auth($this->userRepo())); }
    public function authService(): S\AuthService { return $this->once('authService', fn() => new S\AuthService($this->userRepo())); }
    public function pricing(): S\PricingService { return $this->once('pricing', fn() => new S\PricingService($this->pricingRepo())); }
    public function dispatch(): S\DispatchService {
        return $this->once('dispatch', fn() => new S\DispatchService($this->pdo, $this->orderRepo(), $this->userRepo(), $this->proposalRepo()));
    }
    public function orders(): S\OrderService {
        return $this->once('orders', fn() => new S\OrderService($this->pdo, $this->orderRepo(), $this->routeRepo(), $this->incidentRepo(),
            $this->paymentRepo(), $this->pricing(), $this->routing(), $this->dispatch(), $this->productRepo()));
    }
    public function routes(): S\RouteService {
        return $this->once('routes', fn() => new S\RouteService($this->pdo, $this->routeRepo(), $this->orderRepo(), $this->vehicleRepo(), $this->userRepo(), $this->routing()));
    }
    public function reweigh(): S\ReweighService {
        return $this->once('reweigh', fn() => new S\ReweighService($this->pdo, $this->orderRepo(), $this->incidentRepo(), $this->paymentRepo(), $this->pricing(), $this->routes()));
    }
    public function payments(): S\PaymentService {
        return $this->once('payments', fn() => new S\PaymentService($this->pdo, $this->orderRepo(), $this->paymentRepo(), $this->incidentRepo(),
            \CourierFlow\Payments\MockGatewayClient::fromConfig(), $this->dispatch(), $this->reweigh()));
    }
    public function products(): S\ProductService { return $this->once('products', fn() => new S\ProductService($this->productRepo())); }
    public function accounts(): S\AccountService { return $this->once('accounts', fn() => new S\AccountService($this->userRepo())); }
    public function vehicles(): S\VehicleService { return $this->once('vehicles', fn() => new S\VehicleService($this->vehicleRepo(), $this->userRepo())); }
    public function users(): S\UserService { return $this->once('users', fn() => new S\UserService($this->userRepo())); }
    public function admin(): S\AdminService {
        return $this->once('admin', fn() => new S\AdminService($this->userRepo(), $this->statsRepo(), $this->orders()));
    }
    public function stats(): S\StatsService { return $this->once('stats', fn() => new S\StatsService($this->statsRepo())); }
}
