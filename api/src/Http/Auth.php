<?php
declare(strict_types=1);
namespace CourierFlow\Http;

use CourierFlow\Repositories\UserRepository;
use CourierFlow\Support\LogisticsException;

/**
 * Bridge between the login module and the logistics engine.
 *
 * The login stores the logged-in user's id in the PHP session. This class reads it and loads the
 * user (and role) fresh from the database, so a role change or rejection takes effect immediately.
 * If the login module uses a different session key, change only sessionUserId().
 */
final class Auth {
    public function __construct(private UserRepository $users) {}

    private function sessionUserId(): ?int {
        $id = $_SESSION['user_id'] ?? ($_SESSION['user']['id'] ?? null);
        return is_numeric($id) ? (int)$id : null;
    }

    public function user(): ?array {
        $id = $this->sessionUserId();
        if ($id === null) return null;
        $user = $this->users->findById($id);
        if (!$user || $user['approval_status'] === 'Rejected') return null;
        return ['id' => (int)$user['id'], 'role' => $user['role'], 'name' => $user['name'], 'approval_status' => $user['approval_status']];
    }

    /** @param string ...$roles allowed roles (empty = any logged-in user) */
    public function require(string ...$roles): array {
        $user = $this->user();
        if (!$user) throw new LogisticsException('Please log in first', 401);
        if ($roles && !in_array($user['role'], $roles, true)) throw LogisticsException::forbidden();
        if (in_array($user['role'], ['courier', 'staff'], true) && $user['approval_status'] !== 'Approved') {
            $approver = $user['role'] === 'courier' ? 'staff' : 'admin';
            throw LogisticsException::forbidden("Your {$user['role']} account is still waiting for {$approver} approval");
        }
        return $user;
    }
}
