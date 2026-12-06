<?php
declare(strict_types=1);
/**
 * Local development server WITHOUT Apache:
 *   php -S localhost:8000 tests/dev_server.php      (run from the project root)
 * Sends /api/... to api/index.php and serves the HTML/CSS/JS files.
 *
 * It also has a DEV-ONLY login shortcut for testing the logistics pages before the login module is merged:
 *   http://localhost:8000/__dev/login?email=courier@courier.demo
 * This file is never used by Apache/XAMPP.
 */
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if (str_starts_with($path, '/__dev/login')) {
    require __DIR__ . '/../api/src/bootstrap.php';
    session_start();
    $user = (new CourierFlow\Repositories\UserRepository(CourierFlow\Database::connection()))->findForAuthentication((string)($_GET['email'] ?? ''));
    if (!$user) { http_response_code(404); exit('No such user'); }
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$user['id'];
    $target = ['courier' => 'courier.html#available', 'client' => 'client.html#orders', 'admin' => 'admin.html#logistics', 'staff' => 'staff.html'][$user['role']];
    header('Location: /' . $target);
    exit;
}
if (str_starts_with($path, '/api/')) {
    require __DIR__ . '/../api/index.php';
    return true;
}
return false; // let PHP's built-in server serve the static file
