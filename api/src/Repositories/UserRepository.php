<?php
declare(strict_types=1);
namespace CourierFlow\Repositories;

use PDO;
use InvalidArgumentException;

final class UserRepository {
    public function __construct(private PDO $pdo) {}

    public function findById(int $id): ?array {
        $stmt = $this->pdo->prepare('SELECT id, name, username, email, phone, nif, department, role, approval_status, approved_by, last_lat, last_lng, created_at FROM users WHERE id = :id');
        $stmt->execute(['id' => $id]);
        return $stmt->fetch() ?: null;
    }

    // For authentication only; never expose the returned password_hash to an API response.
    public function findForAuthentication(string $email): ?array {
        $stmt = $this->pdo->prepare('SELECT id, name, username, email, password_hash, role, approval_status FROM users WHERE email = :email');
        $stmt->execute(['email' => trim(strtolower($email))]);
        return $stmt->fetch() ?: null;
    }

    public function create(array $data): int {
        foreach (['name', 'username', 'email', 'password_hash', 'role'] as $field) {
            if (!isset($data[$field]) || !is_string($data[$field]) || trim($data[$field]) === '') {
                throw new InvalidArgumentException("Missing or invalid user field: $field");
            }
        }
        if (!in_array($data['role'], ['client','courier','staff','admin'], true)) {
            throw new InvalidArgumentException('Unsupported role');
        }
        $stmt = $this->pdo->prepare('INSERT INTO users (name, username, email, password_hash, phone, nif, role, approval_status) VALUES (:name, :username, :email, :password_hash, :phone, :nif, :role, :approval_status)');
        $stmt->execute([
            'name' => trim($data['name']), 'username' => trim($data['username']),
            'email' => trim(strtolower($data['email'])), 'password_hash' => $data['password_hash'],
            'phone' => $data['phone'] ?? null, 'nif' => $data['nif'] ?? null,
            'role' => $data['role'], 'approval_status' => $data['approval_status'] ?? 'Pending',
        ]);
        return (int)$this->pdo->lastInsertId();
    }

    // Authorization (reviewer role, account ownership) belongs in the BLL.
    public function setApproval(int $userId, string $status, int $reviewerId): bool {
        if (!in_array($status, ['Approved', 'Rejected'], true)) {
            throw new InvalidArgumentException('Invalid approval status');
        }
        $stmt = $this->pdo->prepare('UPDATE users SET approval_status = :status, approved_by = :reviewer WHERE id = :id');
        $stmt->execute(['status' => $status, 'reviewer' => $reviewerId, 'id' => $userId]);
        return $stmt->rowCount() > 0;
    }


    // Approved couriers, as long as the shared vehicle pool has an approved, valid vehicle big enough for the parcel,
    // and no live proposal right now. Distances are computed in the BLL (DispatchService).
    public function findDispatchableCouriers(float $weightKg, float $volumeM3): array {
        $stmt = $this->pdo->prepare("SELECT u.id, u.name, u.last_lat, u.last_lng FROM users u
            WHERE u.role = 'courier' AND u.approval_status = 'Approved'
              AND EXISTS (SELECT 1 FROM vehicles v JOIN vehicle_types t ON t.id = v.vehicle_type_id
                          WHERE v.approval_status = 'Approved' AND v.insurance_expiry_date >= CURRENT_DATE() AND v.inspection_expiry_date >= CURRENT_DATE()
                            AND t.max_weight_kg >= :w AND t.max_volume_m3 >= :vol)
              AND NOT EXISTS (SELECT 1 FROM dispatch_proposals p WHERE p.courier_id = u.id AND p.status = 'Pending' AND p.expires_at > NOW())");
        $stmt->execute(['w' => $weightKg, 'vol' => $volumeM3]);
        return $stmt->fetchAll();
    }

    // WP3: a courier's location is the location of the last drop-off they did.
    public function updateLastPosition(int $userId, float $lat, float $lng): void {
        $stmt = $this->pdo->prepare('UPDATE users SET last_lat = :lat, last_lng = :lng WHERE id = :id');
        $stmt->execute(['lat' => $lat, 'lng' => $lng, 'id' => $userId]);
    }

    // ---------------------------------------------------------------------
    // Profiles and staff governance (Admin panel)
    // ---------------------------------------------------------------------

    public function findByRole(string $role): array {
        $stmt = $this->pdo->prepare('SELECT u.id, u.name, u.username, u.email, u.phone, u.nif, u.department, u.role, u.approval_status,
                u.approved_by, a.name AS approved_by_name, a.email AS approved_by_email, u.created_at
            FROM users u LEFT JOIN users a ON a.id = u.approved_by WHERE u.role = :role ORDER BY u.created_at DESC, u.id DESC');
        $stmt->execute(['role' => $role]);
        return $stmt->fetchAll();
    }

    /** True when another account (not $exceptId) already uses this e-mail or username. */
    public function isTaken(string $field, string $value, ?int $exceptId = null): bool {
        if (!in_array($field, ['email', 'username'], true)) throw new InvalidArgumentException('Invalid field');
        $stmt = $this->pdo->prepare("SELECT 1 FROM users WHERE $field = :v AND id <> :id LIMIT 1");
        $stmt->execute(['v' => $value, 'id' => $exceptId ?? 0]);
        return (bool)$stmt->fetchColumn();
    }

    public function updateProfile(int $id, array $p): void {
        $stmt = $this->pdo->prepare('UPDATE users SET name = :name, username = :username, email = :email, phone = :phone, nif = :nif, department = :department WHERE id = :id');
        $stmt->execute(['name' => $p['name'], 'username' => $p['username'], 'email' => strtolower($p['email']),
            'phone' => $p['phone'], 'nif' => $p['nif'], 'department' => $p['department'], 'id' => $id]);
    }

    public function setDepartment(int $id, ?string $department): void {
        $stmt = $this->pdo->prepare('UPDATE users SET department = :d WHERE id = :id');
        $stmt->execute(['d' => $department, 'id' => $id]);
    }

    public function resetApproval(int $id): void {
        $stmt = $this->pdo->prepare("UPDATE users SET approval_status = 'Pending', approved_by = NULL WHERE id = :id");
        $stmt->execute(['id' => $id]);
    }

    public function delete(int $id): bool {
        $stmt = $this->pdo->prepare('DELETE FROM users WHERE id = :id');
        $stmt->execute(['id' => $id]);
        return $stmt->rowCount() === 1;
    }

    /** @return list<array{role:string, approval_status:string, total:int}> */
    public function countByRoleAndApproval(): array {
        return $this->pdo->query('SELECT role, approval_status, COUNT(*) AS total FROM users GROUP BY role, approval_status')->fetchAll();
    }

    public function findAll(?string $role = null): array {
        if ($role !== null) {
            return $this->findByRole($role);
        }
        return $this->pdo->query('SELECT u.id, u.name, u.username, u.email, u.phone, u.nif, u.department, u.role, u.approval_status,
                u.approved_by, a.name AS approved_by_name, a.email AS approved_by_email, u.created_at
            FROM users u LEFT JOIN users a ON a.id = u.approved_by ORDER BY u.created_at DESC, u.id DESC')->fetchAll();
    }

    public function setRole(int $id, string $role): void {
        if (!in_array($role, ['client', 'courier', 'staff', 'admin'], true)) {
            throw new InvalidArgumentException('Unsupported role');
        }
        $stmt = $this->pdo->prepare('UPDATE users SET role = :role WHERE id = :id');
        $stmt->execute(['role' => $role, 'id' => $id]);
    }
}
