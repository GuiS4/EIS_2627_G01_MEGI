<?php
declare(strict_types=1);
namespace CourierFlow\Services;

use CourierFlow\Repositories\UserRepository;
use CourierFlow\Support\LogisticsException;
use PDOException;

/**
 * Role-aware CRUD and approval workflows for users (Client, Courier, Staff, Admin).
 */
final class UserService {
    private const ALL_ROLES = ['client', 'courier', 'staff', 'admin'];

    public function __construct(private UserRepository $users) {}

    public function list(array $actor, ?string $roleFilter = null): array {
        $role = $roleFilter !== null ? strtolower(trim($roleFilter)) : null;
        if ($role !== null && !in_array($role, self::ALL_ROLES, true)) {
            throw LogisticsException::invalid('Invalid role filter. Use client, courier, staff, or admin.');
        }

        if ($actor['role'] === 'staff') {
            if ($role !== null && !in_array($role, ['courier', 'client'], true)) {
                throw LogisticsException::forbidden('Staff can only view courier and client accounts.');
            }
            if ($role !== null) {
                return array_map([self::class, 'view'], $this->users->findByRole($role));
            }
            $rows = array_merge($this->users->findByRole('courier'), $this->users->findByRole('client'));
            return array_map([self::class, 'view'], $rows);
        }

        if ($actor['role'] !== 'admin') {
            throw LogisticsException::forbidden('Only Staff or Admin can list user accounts.');
        }

        return array_map([self::class, 'view'], $this->users->findAll($role));
    }

    public function get(array $actor, int $id): array {
        $user = $this->users->findById($id) ?? throw LogisticsException::notFound('User');
        if ($actor['role'] === 'admin' || (int)$actor['id'] === $id) {
            return self::view($user);
        }
        if ($actor['role'] === 'staff' && in_array($user['role'], ['courier', 'client'], true)) {
            return self::view($user);
        }
        throw LogisticsException::forbidden('You are not allowed to view this user.');
    }

    public function create(array $actor, array $in): array {
        $role = strtolower(trim((string)($in['role'] ?? ($actor['role'] === 'staff' ? 'courier' : ''))));
        if (!in_array($role, self::ALL_ROLES, true)) {
            throw LogisticsException::invalid('Select a valid role (client, courier, staff, or admin).');
        }
        if ($actor['role'] === 'staff' && $role !== 'courier') {
            throw LogisticsException::forbidden('Staff can only create courier accounts.');
        }
        if (!in_array($actor['role'], ['staff', 'admin'], true)) {
            throw LogisticsException::forbidden('Only Staff or Admin can create accounts here.');
        }

        $profile = AccountService::validateProfile($this->users, $in, null);
        $rawPassword = (string)($in['password'] ?? '');
        $tempPassword = null;
        if ($rawPassword !== '') {
            if (strlen($rawPassword) < 6 || strlen($rawPassword) > 128) {
                throw LogisticsException::invalid('Password must be between 6 and 128 characters.');
            }
            $password = $rawPassword;
        } else {
            $tempPassword = bin2hex(random_bytes(6));
            $password = $tempPassword;
        }

        $requestedStatus = (string)($in['approval_status'] ?? ($role === 'client' ? 'Approved' : 'Pending'));
        if (!in_array($requestedStatus, ['Pending', 'Approved', 'Rejected'], true)) {
            throw LogisticsException::invalid('approval_status must be Pending, Approved, or Rejected.');
        }

        $id = $this->users->create([
            'name' => $profile['name'],
            'username' => $profile['username'],
            'email' => $profile['email'],
            'phone' => $profile['phone'],
            'nif' => $profile['nif'],
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'role' => $role,
            'approval_status' => $requestedStatus === 'Approved' ? 'Approved' : 'Pending',
        ]);

        if ($profile['department'] !== null) {
            $this->users->setDepartment($id, $profile['department']);
        }
        if ($requestedStatus === 'Approved' || $requestedStatus === 'Rejected') {
            $this->users->setApproval($id, $requestedStatus, (int)$actor['id']);
        }

        $created = self::view($this->users->findById($id));
        return $tempPassword !== null ? $created + ['temporary_password' => $tempPassword] : $created;
    }

    public function update(array $actor, int $id, array $in): array {
        $existing = $this->users->findById($id) ?? throw LogisticsException::notFound('User');

        if ($actor['role'] === 'staff') {
            if ($existing['role'] !== 'courier') {
                throw LogisticsException::forbidden('Staff can only edit courier accounts.');
            }
        } elseif ($actor['role'] !== 'admin') {
            throw LogisticsException::forbidden('Only Staff or Admin can edit user accounts.');
        }

        $merged = [
            'name' => $in['name'] ?? $existing['name'],
            'username' => $in['username'] ?? $existing['username'],
            'email' => $in['email'] ?? $existing['email'],
            'phone' => array_key_exists('phone', $in) ? $in['phone'] : ($existing['phone'] ?? ''),
            'nif' => array_key_exists('nif', $in) ? $in['nif'] : ($existing['nif'] ?? ''),
            'department' => array_key_exists('department', $in) ? $in['department'] : ($existing['department'] ?? ''),
        ];
        $profile = AccountService::validateProfile($this->users, $merged, $id);
        $this->users->updateProfile($id, $profile);

        if ($actor['role'] === 'admin' && isset($in['role'])) {
            $newRole = strtolower(trim((string)$in['role']));
            if (!in_array($newRole, self::ALL_ROLES, true)) {
                throw LogisticsException::invalid('Invalid role.');
            }
            if ((int)$actor['id'] === $id && $newRole !== 'admin') {
                throw LogisticsException::conflict('You cannot remove your own admin role.');
            }
            $this->users->setRole($id, $newRole);
        }

        if (isset($in['approval_status']) && $in['approval_status'] !== $existing['approval_status']) {
            $status = (string)$in['approval_status'];
            if ($status === 'Pending') {
                $this->users->resetApproval($id);
            } elseif (in_array($status, ['Approved', 'Rejected'], true)) {
                $this->users->setApproval($id, $status, (int)$actor['id']);
            } else {
                throw LogisticsException::invalid('Invalid approval status.');
            }
        }

        return self::view($this->users->findById($id));
    }

    public function setApproval(array $reviewer, int $id, string $status): array {
        $target = $this->users->findById($id) ?? throw LogisticsException::notFound('User');
        if ($reviewer['role'] === 'staff' && $target['role'] !== 'courier') {
            throw LogisticsException::forbidden('Staff can only approve or reject courier accounts.');
        }
        if (!in_array($reviewer['role'], ['staff', 'admin'], true)) {
            throw LogisticsException::forbidden('Only Staff or Admin can change approval status.');
        }
        $this->users->setApproval($id, $status, (int)$reviewer['id']);
        return self::view($this->users->findById($id));
    }

    public function delete(array $actor, int $id): array {
        if ((int)$actor['id'] === $id) {
            throw LogisticsException::conflict('You cannot delete your own account.');
        }
        $target = $this->users->findById($id) ?? throw LogisticsException::notFound('User');
        if ($actor['role'] === 'staff' && $target['role'] !== 'courier') {
            throw LogisticsException::forbidden('Staff can only delete courier accounts.');
        }
        if (!in_array($actor['role'], ['staff', 'admin'], true)) {
            throw LogisticsException::forbidden('Only Staff or Admin can delete accounts.');
        }

        try {
            $this->users->delete($id);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                throw LogisticsException::conflict('Cannot delete this user because they have related orders, vehicles, or routes.');
            }
            throw $e;
        }
        return ['deleted' => $id];
    }

    public static function view(array $u): array {
        return AccountService::view($u) + [
            'approved_by' => isset($u['approved_by']) && $u['approved_by'] !== null ? (int)$u['approved_by'] : null,
            'approved_by_name' => $u['approved_by_name'] ?? null,
            'approved_by_email' => $u['approved_by_email'] ?? null,
        ];
    }
}
