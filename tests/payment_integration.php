<?php
declare(strict_types=1);
/**
 * Integration test of WP1 (payments) against a LOCAL MySQL database, including the RTO fee of WP4.
 * The gateway runs in simulation mode, so no internet is needed. Everything is rolled back at the end.
 *   php tests/payment_integration.php
 */
require __DIR__ . '/../api/src/bootstrap.php';

use CourierFlow\Container;
use CourierFlow\Database;
use CourierFlow\Geo\StraightLineRouting;
use CourierFlow\Payments\MockGatewayClient;
use CourierFlow\Services\PaymentService;
use CourierFlow\Support\LogisticsException;

function ensure(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
    echo "PASS: $message\n";
}
function expectError(callable $fn, int $status, string $message): void {
    try { $fn(); } catch (LogisticsException $e) {
        ensure($e->status() === $status, "$message (HTTP $status: {$e->getMessage()})");
        return;
    }
    throw new RuntimeException("Expected an error: $message");
}

$_SESSION = [];
$pdo = null;
try {
    $pdo = Database::connection();
    $pdo->beginTransaction();
    $c = new Container($pdo, new StraightLineRouting());
    $payments = new PaymentService($pdo, $c->orderRepo(), $c->paymentRepo(), $c->incidentRepo(),
        new MockGatewayClient('', '', true), $c->dispatch(), $c->reweigh());
    // Simulated checkout: the client "chooses" an outcome, as on the MockGateway page.
    $pay = function (string $url, string $outcome) use ($payments): string {
        parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
        $payments->simulate($q['payment_intent'], $outcome);
        return $q['payment_intent'];
    };
    $return = 'http://localhost:8000/client.html';

    $pdo->exec('UPDATE pricing_settings SET base_fee = 2.50, rate_per_km = 0.40, rate_per_kg = 0.30 WHERE id = 1');
    $pdo->exec("UPDATE dispatch_proposals SET status = 'Expired' WHERE status = 'Pending'");
    $pdo->exec("UPDATE orders SET payment_status = 'Pending' WHERE payment_status = 'Paid' AND status = 'Pending' AND courier_id IS NULL");
    $pdo->exec("UPDATE users SET approval_status = 'Pending' WHERE role = 'courier'");

    $n = bin2hex(random_bytes(4));
    $hash = password_hash('x', PASSWORD_DEFAULT);
    $user = fn(string $role, string $tag) => $c->userRepo()->create(['name' => "Pay $tag", 'username' => "pay_{$tag}_$n", 'email' => "pay.$tag.$n@example.test",
        'password_hash' => $hash, 'role' => $role, 'approval_status' => 'Approved']);
    $client = $user('client', 'client');
    $other = $user('client', 'other');
    $courier = $user('courier', 'courier');
    $staff = $user('staff', 'staff');
    $c->userRepo()->updateLastPosition($courier, 38.7230, -9.1390);
    $type = (int)$pdo->query("SELECT id FROM vehicle_types WHERE name = 'Van'")->fetchColumn();
    $vehicle = $c->vehicleRepo()->create(['courier_id' => $courier, 'vehicle_type_id' => $type, 'model' => 'Pay Van', 'license_plate' => "P-$n",
        'insurance_expiry_date' => '2030-01-01', 'inspection_expiry_date' => '2030-01-01', 'insurance_document_name' => 'i.pdf', 'inspection_document_name' => 'p.pdf']);
    $c->vehicleRepo()->setApproval($vehicle, 'Approved', $staff);

    $order = $c->orders()->create($client, ['origin_address' => 'Rossio, Lisboa', 'destination_address' => 'Belem, Lisboa',
        'origin_lat' => 38.7214, 'origin_lng' => -9.1399, 'destination_lat' => 38.6970, 'destination_lng' => -9.2060, 'weight_kg' => 10, 'volume_m3' => 0.05])['order'];
    $id = $order['id'];

    // ---- WP1: initial payment ----
    expectError(fn() => $payments->startOrderPayment($other, $id, $return), 404, 'A client cannot pay somebody else\'s order');
    $first = $pay($payments->startOrderPayment($client, $id, $return)['payment_url'], 'failed');
    expectError(fn() => $payments->confirm($other, $first), 404, 'A client cannot confirm somebody else\'s payment');
    $r = $payments->confirm($client, $first);
    ensure($r['status'] === 'Failed' && $c->orderRepo()->findById($id)['payment_status'] === 'Failed', 'Declined payment: order stays unpaid (Failed)');
    ensure($c->dispatch()->proposalsForCourier($courier) === [], 'Unpaid order is NOT offered to couriers');

    $url = $payments->startOrderPayment($client, $id, $return)['payment_url'];
    parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
    ensure($payments->confirm($client, $q['payment_intent'], 'succeeded')['status'] === 'Pending', 'redirect_status=succeeded in the URL alone does NOT mark it paid');
    $pay($url, 'succeeded');
    $r = $payments->confirm($client, $q['payment_intent']);
    ensure($r['status'] === 'Succeeded' && $r['dispatched'], 'Successful payment: order Paid and offered to the nearest courier');
    ensure($c->orderRepo()->findById($id)['payment_status'] === 'Paid', 'Order payment_status is Paid');
    ensure($payments->confirm($client, $q['payment_intent'])['status'] === 'Succeeded', 'Reloading the return page does not pay twice');
    expectError(fn() => $payments->startOrderPayment($client, $id, $return), 409, 'A paid order cannot be paid again');
    $attempts = $payments->listForOrder($client, $id);
    ensure(count($attempts) === 2 && $attempts[0]['status'] === 'Failed' && $attempts[1]['status'] === 'Succeeded', 'Both attempts are recorded');

    // ---- WP4: RTO fee paid through the gateway ----
    $proposal = $c->dispatch()->proposalsForCourier($courier)[0];
    $c->dispatch()->accept($courier, $proposal['proposal_id']);
    $route = $c->routes()->create($courier, $vehicle, [$id]);
    $c->routes()->start($courier, $route['route']['id']);
    expectError(fn() => $payments->startRtoPayment($client, $id, 'deliver', $return), 409, 'No RTO fee to pay before re-weighting');
    $rto = $c->reweigh()->reweigh($courier, $id, 14);
    $due = $rto['explanation']['amount_due'];
    ensure($rto['order']['status'] === 'RTO Hold', "Heavier parcel puts the order on RTO hold (EUR $due due)");

    $failed = $pay($payments->startRtoPayment($client, $id, 'deliver', $return)['payment_url'], 'failed');
    $payments->confirm($client, $failed);
    ensure($c->orderRepo()->findById($id)['status'] === 'RTO Hold', 'Declined RTO payment: order stays on hold');

    $ok = $pay($payments->startRtoPayment($client, $id, 'deliver', $return)['payment_url'], 'succeeded');
    $r = $payments->confirm($client, $ok);
    $after = $c->orderRepo()->findById($id);
    ensure($r['status'] === 'Succeeded' && $r['kind'] === 'Adjustment' && $r['resolution'] === 'deliver', 'RTO fee paid through the gateway');
    ensure($after['status'] === 'In Progress' && (float)$after['balance_due'] == 0.0, 'Order resumes In Progress, nothing left to pay');
    $adjust = array_values(array_filter($payments->listForOrder($client, $id), fn($p) => $p['kind'] === 'Adjustment' && $p['status'] === 'Succeeded'));
    ensure(count($adjust) === 1 && abs($adjust[0]['amount'] - $due) < 0.011, 'Exactly one successful Adjustment payment with the right amount');

    echo "ALL PAYMENT TESTS PASSED (rolled back)\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'FAILED: ' . $error->getMessage() . "\n" . $error->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    if ($pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
}
exit($exitCode ?? 0);
