<?php
declare(strict_types=1);
/**
 * Integration test of the whole logistics flow against a LOCAL MySQL database.
 * Everything runs inside one transaction that is rolled back at the end, so no data is kept.
 *   php tests/logistics_integration.php
 */
require __DIR__ . '/../api/src/bootstrap.php';

use CourierFlow\Container;
use CourierFlow\Database;
use CourierFlow\Geo\StraightLineRouting;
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

$pdo = null;
try {
    $pdo = Database::connection();
    $pdo->beginTransaction();
    // Straight-line routing keeps the test fast and independent of the internet.
    $c = new Container($pdo, new StraightLineRouting());
    $pdo->exec('UPDATE pricing_settings SET base_fee = 2.50, rate_per_km = 0.40, rate_per_kg = 0.30 WHERE id = 1'); // spec defaults
    // Isolate this test from demo/seed data: park other waiting orders and live proposals.
    $pdo->exec("UPDATE dispatch_proposals SET status = 'Expired' WHERE status = 'Pending'");
    $pdo->exec("UPDATE orders SET payment_status = 'Pending' WHERE payment_status = 'Paid' AND status = 'Pending' AND courier_id IS NULL");
    $pdo->exec("UPDATE users SET approval_status = 'Pending' WHERE role = 'courier'"); // only this test's couriers take part

    $n = bin2hex(random_bytes(4));
    $hash = password_hash('x', PASSWORD_DEFAULT);
    $user = fn(string $role, string $name) => $c->userRepo()->create(['name' => $name, 'username' => "{$role}_$n" . random_int(0, 9999), 'email' => "$role.$n." . random_int(0, 99999) . '@example.test', 'password_hash' => $hash, 'role' => $role, 'approval_status' => 'Approved']);
    $client = $user('client', 'Test Client');
    $near = $user('courier', 'Near Courier');
    $far = $user('courier', 'Far Courier');
    $staff = $user('staff', 'Test Staff');
    // Courier position = last drop-off. Pickups are in Lisbon, far away from any Porto demo data.
    $c->userRepo()->updateLastPosition($near, 38.7230, -9.1390);   // ~0.2 km from pickup
    $c->userRepo()->updateLastPosition($far, 38.7600, -9.1000);    // ~5 km from pickup
    $vanType = (int)$pdo->query("SELECT id FROM vehicle_types WHERE name = 'Moto'")->fetchColumn();
    $vehicleId = $c->vehicleRepo()->create(['courier_id' => $near, 'vehicle_type_id' => $vanType, 'model' => 'Test Moto', 'license_plate' => "T-$n",
        'insurance_expiry_date' => '2030-01-01', 'inspection_expiry_date' => '2030-01-01', 'insurance_document_name' => 'i.pdf', 'inspection_document_name' => 'p.pdf']);
    $c->vehicleRepo()->setApproval($vehicleId, 'Approved', $staff);

    // ---- Pricing + order creation ----
    $created = $c->orders()->create($client, ['origin_address' => 'Rossio, Lisboa', 'destination_address' => 'Belem, Lisboa',
        'origin_lat' => 38.7214, 'origin_lng' => -9.1399, 'destination_lat' => 38.6970, 'destination_lng' => -9.2060, 'weight_kg' => 10, 'volume_m3' => 0.05]);
    $o1 = $created['order']['id'];
    ensure($created['order']['status'] === 'Pending' && $created['order']['payment_status'] === 'Unpaid', 'Client creates an unpaid Pending order');
    $p = $created['pricing'];
    ensure(abs($p['total_price'] - round(2.5 + $p['distance_km'] * 0.4 + 10 * 0.3, 2)) < 0.011, "Order priced with the formula ({$p['distance_km']} km -> EUR {$p['total_price']})");
    ensure($c->dispatch()->dispatchOrder($o1) === null, 'Unpaid order is NOT offered to couriers');

    // ---- WP3 dispatch ----
    $paid = $c->orders()->demoPay($client, $o1);
    ensure($paid['order']['payment_status'] === 'Paid' && $paid['dispatched'], 'After payment the order enters the dispatch queue');
    $nearProposals = $c->dispatch()->proposalsForCourier($near);
    ensure(count($nearProposals) === 1 && $nearProposals[0]['order']['id'] === $o1, 'Nearest courier receives the proposal first');
    ensure($nearProposals[0]['seconds_left'] > 50 && $nearProposals[0]['seconds_left'] <= 60, 'Proposal has a 60-second response window');
    ensure(count($c->dispatch()->proposalsForCourier($far)) === 0, 'Farther courier receives nothing yet');
    $declined = $c->dispatch()->decline($near, $nearProposals[0]['proposal_id']);
    ensure($declined['reassigned'], 'Decline sends the order to the next courier');
    $farProposals = $c->dispatch()->proposalsForCourier($far);
    ensure(count($farProposals) === 1, 'Next-nearest courier now has the proposal');
    // Simulate the 60 s passing without an answer.
    $pdo->prepare('UPDATE dispatch_proposals SET expires_at = DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE id = ?')->execute([$farProposals[0]['proposal_id']]);
    expectError(fn() => $c->dispatch()->accept($far, $farProposals[0]['proposal_id']), 409, 'Cannot accept an expired proposal');
    $c->dispatch()->sweep();
    $status = $pdo->query('SELECT status FROM dispatch_proposals WHERE id = ' . (int)$farProposals[0]['proposal_id'])->fetchColumn();
    ensure($status === 'Expired', 'Sweep marks the unanswered proposal as Expired');
    // Both refused recently -> nobody left for this order during the cool-down.
    ensure($c->dispatch()->proposalsForCourier($near) === [], 'Couriers who refused are not asked again during the cool-down');
    $pdo->prepare("UPDATE dispatch_proposals SET responded_at = DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE order_id = ?")->execute([$o1]);
    $again = $c->dispatch()->proposalsForCourier($near);
    ensure(count($again) === 1, 'After the cool-down the nearest courier is asked again');
    $accepted = $c->dispatch()->accept($near, $again[0]['proposal_id']);
    ensure($accepted['status'] === 'Initiated' && $accepted['courier_id'] === $near, 'Accepting assigns the order (status Initiated)');

    // Second and third orders for pooling.
    $mk = function (float $w, float $v) use ($c, $client, $near) {
        $id = $c->orders()->create($client, ['origin_address' => 'Baixa', 'destination_address' => 'Alfama', 'origin_lat' => 38.7110, 'origin_lng' => -9.1370,
            'destination_lat' => 38.7120, 'destination_lng' => -9.1300, 'weight_kg' => $w, 'volume_m3' => $v])['order']['id'];
        $c->orders()->demoPay($client, $id);
        $prop = $c->dispatch()->proposalsForCourier($near);
        $c->dispatch()->accept($near, $prop[0]['proposal_id']);
        return $id;
    };
    $o2 = $mk(20, 0.10);
    $o3 = $mk(25, 0.05);
    $pool = $c->routes()->poolCandidates($near);
    ensure(count($pool['orders']) === 3, 'Courier sees the 3 accepted orders as pooling candidates');

    // ---- WP2 pooling with capacity validation (Moto: 40 kg / 0.30 m3) ----
    expectError(fn() => $c->routes()->create($near, $vehicleId, [$o1, $o2, $o3]), 422, '55 kg rejected for a 40 kg Moto');
    ensure($pdo->query("SELECT COUNT(*) FROM orders WHERE id IN ($o1,$o2,$o3) AND route_id IS NOT NULL")->fetchColumn() == 0, 'Nothing was saved after the rejection');
    expectError(fn() => $c->routes()->create($far, $vehicleId, [$o1]), 403, 'Another courier cannot pool my orders');
    $route = $c->routes()->create($near, $vehicleId, [$o1, $o2]);
    $routeId = $route['route']['id'];
    ensure($route['capacity']['fits'] && abs($route['capacity']['total_weight_kg'] - 30) < 0.001, 'Route with 2 orders (30 kg) created');
    ensure(count($route['stops']) === 4 && $route['route']['total_distance_km'] > 0, "4 stops planned, distance {$route['route']['total_distance_km']} km");
    ensure(count($route['map']['geometry']) >= 4, 'Route returns a map geometry for Leaflet');
    expectError(fn() => $c->routes()->create($near, $vehicleId, [$o3]), 409, 'Only one active route per courier');

    // ---- Route execution ----
    $stop = fn(int $order, string $type) => array_values(array_filter($c->routes()->detail(['id' => $near, 'role' => 'courier'], $routeId)['stops'],
        fn($s) => $s['order_id'] === $order && $s['type'] === $type))[0]['id'];
    expectError(fn() => $c->routes()->completeStop($near, $routeId, $stop($o1, 'Pickup')), 409, 'Stops cannot be completed before the route starts');
    $started = $c->routes()->start($near, $routeId);
    ensure($started['route']['status'] === 'In Progress' && $started['orders'][0]['status'] === 'In Progress', 'Starting the route sets route and orders In Progress');

    // ---- WP4 re-weighting ----
    $okWeight = $c->reweigh()->reweigh($near, $o2, 19.5);
    ensure($okWeight['rto'] === false, 'Lighter-than-declared parcel continues normally');
    $priceBefore = (float)$c->orderRepo()->findById($o1)['total_price'];
    $rto = $c->reweigh()->reweigh($near, $o1, 14);
    ensure($rto['rto'] === true && $rto['order']['status'] === 'RTO Hold', 'Heavier parcel (14 kg vs 10 kg) triggers RTO Hold');
    $e = $rto['explanation'];
    ensure(abs($e['weight_adjustment'] - round($rto['recalculated_price']['total_price'] - $priceBefore, 2)) < 0.011, "Weight adjustment = new price - old price (EUR {$e['weight_adjustment']})");
    ensure(abs($e['weight_adjustment'] - 1.20) < 0.011, '4 kg extra x 0.30 = EUR 1.20 weight adjustment');
    ensure(abs($e['amount_due'] - ($e['weight_adjustment'] + $e['distance_adjustment'])) < 0.011, "Amount due = weight + distance adjustment (EUR {$e['amount_due']})");
    expectError(fn() => $c->routes()->completeStop($near, $routeId, $stop($o1, 'Pickup')), 409, 'Courier must halt an order on RTO hold');
    $clientView = $c->orders()->listForClient($client);
    $held = array_values(array_filter($clientView, fn($o) => $o['id'] === $o1))[0];
    ensure($held['rto'] !== null && str_contains($held['rto']['message'], 'weighed 14.00 kg'), 'Client sees the explanation and amount');
    expectError(fn() => $c->reweigh()->demoSettle($client, $o2, 'deliver'), 409, 'Cannot pay RTO for an order that is not on hold');
    $settled = $c->reweigh()->demoSettle($client, $o1, 'deliver');
    ensure($settled['order']['status'] === 'In Progress' && $settled['order']['balance_due'] == 0, 'After paying, the order resumes In Progress');
    ensure(abs($settled['order']['total_price'] - ($priceBefore + $e['amount_due'])) < 0.011, 'Total price now includes the adjustment');

    // ---- Deliver everything ----
    expectError(fn() => $c->routes()->completeStop($near, $routeId, $stop($o2, 'Dropoff')), 409, 'Drop-off before pickup is refused');
    foreach ([[$o1, 'Pickup'], [$o2, 'Pickup'], [$o1, 'Dropoff']] as [$oid, $type]) $c->routes()->completeStop($near, $routeId, $stop($oid, $type));
    ensure($c->orderRepo()->findById($o1)['status'] === 'Completed', 'Drop-off completes the order');
    $last = $c->routes()->completeStop($near, $routeId, $stop($o2, 'Dropoff'), 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
    ensure($last['route']['status'] === 'Completed', 'Route is Completed automatically after the last drop-off');
    $pos = $c->userRepo()->findById($near);
    ensure(abs((float)$pos['last_lat'] - 38.7120) < 0.0001, "Courier position updated to the last drop-off");
    $pod = $pdo->query("SELECT signature_path FROM proof_of_delivery WHERE order_id = $o2")->fetchColumn();
    ensure(is_string($pod) && is_file(__DIR__ . '/../' . $pod), 'e-POD signature stored');
    @unlink(__DIR__ . '/../' . $pod);

    // ---- RTO with return to origin, on a new route ----
    $route2 = $c->routes()->create($near, $vehicleId, [$o3]);
    $c->routes()->start($near, $route2['route']['id']);
    $c->reweigh()->reweigh($near, $o3, 30);
    $ret = $c->reweigh()->demoSettle($client, $o3, 'return');
    ensure($ret['order']['status'] === 'Cancelled', 'Client can choose to have the parcel returned to origin');
    ensure($c->routeRepo()->findById($route2['route']['id'])['status'] === 'Completed', 'Route closes when its only order was returned');

    // ---- Stats ----
    $public = $c->stats()->publicStats();
    ensure($public['routes_completed_today'] >= 2 && $public['couriers'] >= 2, 'Public stats count today\'s routes and couriers');
    $kpi = $c->stats()->logisticsStats();
    ensure($kpi['rto_incidents'] >= 2 && $kpi['orders_by_status']['Completed'] >= 2, 'Staff KPIs include RTO incidents and completed orders');

    // ---- Admin pricing ----
    $new = $c->pricing()->updateSettings($staff, 3, 0.5, 0.25);
    ensure($new['base_fee'] == 3.0 && $new['rate_per_km'] == 0.5, 'Pricing rates can be updated');
    expectError(fn() => $c->pricing()->updateSettings($staff, -1, 0.5, 0.25), 422, 'Negative rates are rejected');

    // ---- Client products -> order (merged client page) ----
    $p1 = $c->products()->create($client, ['description' => 'Monitor', 'category' => 'electronics', 'weight_kg' => 2.5, 'volume_m3' => 0.002]);
    $p2 = $c->products()->create($client, ['description' => 'Folder', 'category' => 'documents', 'weight_kg' => 0.5, 'volume_m3' => 0.001]);
    expectError(fn() => $c->products()->create($client, ['description' => 'X', 'category' => 'food', 'weight_kg' => 1, 'volume_m3' => 0.1]), 422, 'Unknown product category is rejected');
    $withProducts = $c->orders()->create($client, ['origin_address' => 'Rossio, Lisboa', 'destination_address' => 'Belem, Lisboa', 'product_ids' => [$p1['id'], $p2['id']],
        'origin_lat' => 38.7214, 'origin_lng' => -9.1399, 'destination_lat' => 38.6970, 'destination_lng' => -9.2060]);
    ensure($withProducts['order']['declared_weight_kg'] == 3.0 && abs($withProducts['order']['volume_m3'] - 0.003) < 1e-9 && count($withProducts['order']['products']) === 2,
        'Order weight and volume are the totals of the selected products');
    expectError(fn() => $c->products()->delete($client, $p1['id']), 409, 'A product used in an order cannot be removed');
    expectError(fn() => $c->orders()->create($near, ['origin_address' => 'a', 'destination_address' => 'b', 'product_ids' => [$p1['id']],
        'origin_lat' => 38.7, 'origin_lng' => -9.1, 'destination_lat' => 38.69, 'destination_lng' => -9.2]), 404, "Another user's products cannot be ordered");
    $history = $c->orders()->listForCourier($near);
    $delivered = array_values(array_filter($history, fn($o) => $o["id"] === $o2))[0];
    ensure($delivered['status'] === 'Completed' && $delivered['signature_url'] !== null && in_array('Delivered', array_column($delivered['timeline'], 'label'), true),
        'Courier history shows the delivered order with e-POD and timeline');

    // ---- Admin: staff governance + profile ----
    $admin = $user('admin', 'Test Admin');
    $newStaff = $c->admin()->createStaff($admin, ['name' => 'New Staff', 'username' => "new_staff_$n", 'email' => "new.staff.$n@example.test", 'department' => 'QA']);
    ensure($newStaff['staff']['approval_status'] === 'Pending' && strlen($newStaff['temporary_password']) === 10, 'Admin creates a Pending staff account with a one-time password');
    $approved = $c->admin()->setStaffApproval($admin, $newStaff['staff']['id'], 'Approved');
    ensure($approved['approval_status'] === 'Approved' && str_contains((string)$approved['approved_by'], 'Test Admin'), 'Admin approves the staff account (reviewer recorded)');
    expectError(fn() => $c->accounts()->updateMe($admin, ['name' => 'A', 'username' => "new_staff_$n", 'email' => 'a@example.test']), 409, 'Usernames stay unique');
    $c->admin()->deleteStaff($newStaff['staff']['id']);
    ensure(!in_array($newStaff['staff']['id'], array_column($c->admin()->listStaff(), 'id'), true), 'Admin deletes a staff account');
    $overview = $c->admin()->overview();
    ensure($overview['users']['courier']['total'] >= 2 && count($overview['orders']) > 0, 'Admin overview counts users and lists orders');

    echo "ALL INTEGRATION TESTS PASSED (rolled back)\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'FAILED: ' . $error->getMessage() . "\n" . $error->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    if ($pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
}
exit($exitCode ?? 0);
