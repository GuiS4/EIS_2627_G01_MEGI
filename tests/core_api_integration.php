<?php
declare(strict_types=1);

/**
 * Integration tests for Core API CRUD (Vehicles, Users, Orders) and Role Permissions (Part 2).
 * Runs inside a MySQL transaction and rolls back at the end.
 */
require __DIR__ . '/../api/src/bootstrap.php';

use CourierFlow\Container;
use CourierFlow\Database;
use CourierFlow\Geo\StraightLineRouting;
use CourierFlow\Support\LogisticsException;

$pdo = Database::connection();
$pdo->beginTransaction();

$pass = 0;
function ok(bool $cond, string $label): void {
    global $pass;
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $pass++;
    echo "PASS: {$label}\n";
}

function expectStatus(int $expectedStatus, callable $fn, string $label): void {
    try {
        $fn();
        ok(false, "{$label} (did not throw)");
    } catch (LogisticsException $e) {
        ok($e->status() === $expectedStatus, "{$label} (HTTP {$e->status()}: {$e->getMessage()})");
    }
}

try {
    $c = new Container($pdo, new StraightLineRouting());
    $userRepo = $c->userRepo();
    $vehicles = $c->vehicles();
    $users = $c->users();
    $orders = $c->orders();

    $client = $userRepo->findForAuthentication('client@client.demo');
    $courier1 = $userRepo->findForAuthentication('courier@courier.demo');
    $courier2 = $userRepo->findForAuthentication('maria@courier.demo');
    $staff = $userRepo->findForAuthentication('staff@staff.demo');
    $admin = $userRepo->findForAuthentication('admin@admin.demo');

    // =========================================================================
    // 1. VEHICLES CRUD & APPROVALS
    // =========================================================================
    $types = $vehicles->listTypes();
    ok(count($types) >= 4, 'Vehicle types loaded (Bike, Moto, Van, Truck)');

    // Courier creates a vehicle with an expired insurance date
    $expiredVehicle = $vehicles->create($courier1, [
        'vehicle_type' => 'Van',
        'model' => 'Ford Transit Test',
        'license_plate' => 'ZZ-99-TT',
        'insurance_expiry_date' => '2020-01-01',
        'inspection_expiry_date' => '2029-05-01',
        'insurance_document_name' => 'transit-ins.pdf',
        'inspection_document_name' => 'transit-insp.pdf',
    ]);
    ok($expiredVehicle['approval_status'] === 'Pending', 'New vehicle starts Pending');
    ok($expiredVehicle['certificates_valid'] === false, 'Expired insurance flagged as invalid');

    // Duplicate license plate rejected
    expectStatus(409, fn() => $vehicles->create($courier1, [
        'vehicle_type' => 'Van',
        'model' => 'Duplicate Plate Van',
        'license_plate' => 'zz-99-tt',
        'insurance_expiry_date' => '2029-01-01',
        'inspection_expiry_date' => '2029-05-01',
        'insurance_document_name' => 'a.pdf',
        'inspection_document_name' => 'b.pdf',
    ]), 'Duplicate license plate rejected');

    // Invalid document extension rejected
    expectStatus(422, fn() => $vehicles->create($courier1, [
        'vehicle_type' => 'Moto',
        'model' => 'Bad Doc Bike',
        'license_plate' => 'ZZ-88-TT',
        'insurance_expiry_date' => '2029-01-01',
        'inspection_expiry_date' => '2029-05-01',
        'insurance_document_name' => 'virus.exe',
        'inspection_document_name' => 'ok.pdf',
    ]), 'Disallowed certificate extension rejected');

    // Another courier cannot update or delete courier1's vehicle
    expectStatus(403, fn() => $vehicles->update($courier2, $expiredVehicle['id'], ['model' => 'Hijacked']), 'Other courier cannot edit vehicle');
    expectStatus(403, fn() => $vehicles->delete($courier2, $expiredVehicle['id']), 'Other courier cannot delete vehicle');

    // Staff cannot approve vehicle while certificate is expired
    expectStatus(422, fn() => $vehicles->setApproval($staff, $expiredVehicle['id'], 'Approved'), 'Expired vehicle cannot be approved');

    // Staff updates insurance certificate to valid future date, then approves
    $updatedVehicle = $vehicles->update($staff, $expiredVehicle['id'], [
        'insurance_expiry_date' => '2029-12-31',
        'insurance_document_name' => 'transit-ins-2029.pdf',
    ]);
    ok($updatedVehicle['certificates_valid'] === true, 'Updated certificates are now valid');

    $approvedVehicle = $vehicles->setApproval($staff, $expiredVehicle['id'], 'Approved');
    ok($approvedVehicle['approval_status'] === 'Approved', 'Staff approved valid vehicle');
    ok($approvedVehicle['approved_by'] === (int)$staff['id'], 'Approving staff member recorded');

    // Courier deletes their unused vehicle
    $delRes = $vehicles->delete($courier1, $expiredVehicle['id']);
    ok($delRes['deleted'] === $expiredVehicle['id'], 'Vehicle deleted successfully');

    // Deleting a vehicle already referenced by seeded route returns 409
    $allVehicles = $vehicles->listAll();
    $seededVan = array_values(array_filter($allVehicles, fn($v) => $v['license_plate'] === 'AA-12-BC'))[0] ?? null;
    ok($seededVan !== null, 'Seeded van AA-12-BC found');
    expectStatus(409, fn() => $vehicles->delete($admin, $seededVan['id']), 'Vehicle used in routes cannot be deleted');

    // =========================================================================
    // 2. USERS CRUD & ROLE PERMISSIONS
    // =========================================================================
    $staffCourierList = $users->list($staff, 'courier');
    ok(count($staffCourierList) >= 3, 'Staff lists courier accounts');
    expectStatus(403, fn() => $users->list($staff, 'admin'), 'Staff cannot list admin accounts');
    expectStatus(403, fn() => $users->create($staff, [
        'name' => 'Not Allowed Staff',
        'username' => 'notallowed_st',
        'email' => 'notallowed@test.local',
        'role' => 'staff',
    ]), 'Staff cannot create staff accounts');

    $newCourier = $users->create($staff, [
        'name' => 'Joao Estafeta',
        'username' => 'joao_estafeta_test',
        'email' => 'joao_estafeta@test.local',
        'phone' => '+351 911 222 333',
        'nif' => '222333444',
        'role' => 'courier',
        'approval_status' => 'Pending',
    ]);
    ok($newCourier['role'] === 'courier' && !empty($newCourier['temporary_password']), 'Staff creates courier with temporary password');

    $editedCourier = $users->update($staff, $newCourier['id'], ['name' => 'Joao Estafeta Updated']);
    ok($editedCourier['name'] === 'Joao Estafeta Updated', 'Staff updates courier profile');

    $approvedCourier = $users->setApproval($staff, $newCourier['id'], 'Approved');
    ok($approvedCourier['approval_status'] === 'Approved', 'Staff approves courier');

    // Admin can change role and cannot remove own admin role or delete self
    $promoted = $users->update($admin, $newCourier['id'], ['role' => 'client']);
    ok($promoted['role'] === 'client', 'Admin can change user role');
    expectStatus(409, fn() => $users->update($admin, (int)$admin['id'], ['role' => 'client']), 'Admin cannot demote self');
    expectStatus(409, fn() => $users->delete($admin, (int)$admin['id']), 'Admin cannot delete self');

    $delUser = $users->delete($admin, $newCourier['id']);
    ok($delUser['deleted'] === $newCourier['id'], 'Admin deletes unused user');

    // =========================================================================
    // 3. ORDERS CRUD COMPLETION (UPDATE & DELETE UNPAID PENDING)
    // =========================================================================
    $createdOrder = $orders->create((int)$client['id'], [
        'origin_address' => 'FEUP, Porto',
        'destination_address' => 'Aliados, Porto',
        'origin_lat' => 41.1780,
        'origin_lng' => -8.5980,
        'destination_lat' => 41.1496,
        'destination_lng' => -8.6110,
        'weight_kg' => 2.0,
        'volume_m3' => 0.01,
    ]);
    $orderId = $createdOrder['order']['id'];
    $origPrice = $createdOrder['order']['total_price'];

    // Update weight and verify price is recalculated
    $updatedOrder = $orders->update($client, $orderId, [
        'destination_address' => 'Matosinhos, Porto',
        'weight_kg' => 10.0,
        'volume_m3' => 0.01,
    ]);
    ok($updatedOrder['order']['destination_address'] === 'Matosinhos, Porto', 'Client updates unpaid pending order destination');
    ok($updatedOrder['order']['total_price'] > $origPrice, 'Updated order price recalculated higher for heavier parcel');

    // Non-owner cannot edit or delete client's order
    expectStatus(403, fn() => $orders->update($courier1, $orderId, ['weight_kg' => 1.0]), 'Non-owner cannot update order');
    expectStatus(403, fn() => $orders->delete($courier1, $orderId), 'Non-owner cannot delete order');

    // Client deletes unpaid pending order
    $delOrder = $orders->delete($client, $orderId);
    ok($delOrder['deleted'] === $orderId, 'Client deletes unpaid pending order');

    // Paid order cannot be updated or deleted
    $paidOrders = array_values(array_filter($orders->listForClient((int)$client['id']), fn($o) => $o['payment_status'] === 'Paid'));
    ok(count($paidOrders) > 0, 'Seeded paid order found');
    expectStatus(409, fn() => $orders->update($client, $paidOrders[0]['id'], ['weight_kg' => 5.0]), 'Paid order cannot be edited');
    expectStatus(409, fn() => $orders->delete($client, $paidOrders[0]['id']), 'Paid order cannot be deleted');

    echo "ALL CORE API INTEGRATION TESTS PASSED ({$pass} checks, rolled back)\n";
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}
