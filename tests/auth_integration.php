<?php
declare(strict_types=1);

/**
 * Self-contained integration tests for the Authentication & Session module (Part 2).
 * Creates all temporary records inside a MySQL transaction and rolls back at the end,
 * so it runs reliably on both empty (schema-only) and seeded databases.
 */
require __DIR__ . '/../api/src/bootstrap.php';

use CourierFlow\Container;
use CourierFlow\Database;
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
    $c = new Container($pdo);
    $authService = $c->authService();
    $authGuard = $c->auth();
    $userRepo = $c->userRepo();

    $n = bin2hex(random_bytes(4));
    $clientEmail = "client.{$n}@example.test";
    $clientUser = "client_{$n}";
    $courierEmail = "courier.{$n}@example.test";
    $courierUser = "courier_{$n}";
    $staffEmail = "staff.{$n}@example.test";
    $staffUser = "staff_{$n}";

    // 1. Admin self-registration is forbidden
    expectStatus(422, fn() => $authService->register([
        'name' => 'Fake Admin',
        'username' => "fakeadmin_{$n}",
        'email' => "fakeadmin.{$n}@example.test",
        'role' => 'admin',
        'password' => 'Secret123!',
    ]), 'Admin self-registration is rejected');

    // 2. Client self-registration creates an Approved user with a hashed password
    $clientRes = $authService->register([
        'name' => 'Test Client',
        'username' => $clientUser,
        'email' => $clientEmail,
        'phone' => '+351 910 000 111',
        'nif' => '123456789',
        'role' => 'client',
        'password' => 'Secret123!',
        'confirm_password' => 'Secret123!',
    ]);
    ok($clientRes['user']['role'] === 'client', 'Registered client has role client');
    ok($clientRes['user']['approval_status'] === 'Approved', 'Registered client is automatically Approved');
    ok(!isset($clientRes['user']['password_hash']), 'API response never exposes password_hash');

    $stored = $userRepo->findForAuthentication($clientEmail);
    ok($stored !== null && $stored['password_hash'] !== 'Secret123!' && password_verify('Secret123!', $stored['password_hash']), 'Password is stored as a secure hash');

    // 3. Duplicate email and username return 409 Conflict
    expectStatus(409, fn() => $authService->register([
        'name' => 'Dup Email',
        'username' => "unique_user_{$n}",
        'email' => $clientEmail,
        'role' => 'client',
        'password' => 'Secret123!',
    ]), 'Duplicate email rejected');

    expectStatus(409, fn() => $authService->register([
        'name' => 'Dup Username',
        'username' => $clientUser,
        'email' => "unique.{$n}@example.test",
        'role' => 'client',
        'password' => 'Secret123!',
    ]), 'Duplicate username rejected');

    // 4. Wrong password fails with 401
    expectStatus(401, fn() => $authService->login([
        'email' => $clientEmail,
        'password' => 'WrongPass!',
    ]), 'Wrong password rejected');

    // 5. Valid login populates $_SESSION['user_id'] and satisfies Auth::require()
    $_SESSION = [];
    $loginRes = $authService->login([
        'email' => $clientEmail,
        'password' => 'Secret123!',
    ]);
    ok($loginRes['redirect'] === 'client.html', 'Client login returns client.html redirect');
    ok(($_SESSION['user_id'] ?? null) === $clientRes['user']['id'], 'Login sets $_SESSION[user_id]');
    ok($authGuard->require('client')['id'] === $clientRes['user']['id'], 'Auth guard recognizes logged-in client');
    expectStatus(403, fn() => $authGuard->require('admin'), 'Client is blocked from admin-only routes');

    // 6. Logout clears session
    $authService->logout();
    ok(!isset($_SESSION['user_id']), 'Logout clears $_SESSION[user_id]');
    expectStatus(401, fn() => $authGuard->require(), 'Protected route rejects logged-out session');

    // 7. Pending courier & staff cannot log in until approved
    $courierRes = $authService->register([
        'name' => 'Pending Courier',
        'username' => $courierUser,
        'email' => $courierEmail,
        'role' => 'courier',
        'password' => 'CourierPass1!',
    ]);
    ok($courierRes['user']['approval_status'] === 'Pending', 'New courier starts as Pending');
    expectStatus(403, fn() => $authService->login([
        'email' => $courierEmail,
        'password' => 'CourierPass1!',
    ]), 'Pending courier login blocked with 403');

    $staffRes = $authService->register([
        'name' => 'Pending Staff',
        'username' => $staffUser,
        'email' => $staffEmail,
        'role' => 'staff',
        'password' => 'StaffPass1!',
    ]);
    ok($staffRes['user']['approval_status'] === 'Pending', 'New staff starts as Pending');
    expectStatus(403, fn() => $authService->login([
        'email' => $staffEmail,
        'password' => 'StaffPass1!',
    ]), 'Pending staff login blocked with 403');

    // 8. Once approved, courier can log in and receives courier.html redirect
    $userRepo->setApproval($courierRes['user']['id'], 'Approved', $clientRes['user']['id']);
    $approvedLogin = $authService->login([
        'email' => $courierEmail,
        'password' => 'CourierPass1!',
    ]);
    ok($approvedLogin['redirect'] === 'courier.html', 'Approved courier logs in and gets courier.html redirect');

    // Optional check when demo seed data is present
    if ($userRepo->findForAuthentication('client@client.demo') !== null) {
        $demoLogin = $authService->login([
            'email' => 'client@client.demo',
            'password' => 'Client123!',
        ]);
        ok($demoLogin['user']['email'] === 'client@client.demo', 'Seeded demo client authenticates via password_verify');
    }

    echo "ALL AUTH INTEGRATION TESTS PASSED ({$pass} checks, rolled back)\n";
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}
