<?php
declare(strict_types=1);
namespace CourierFlow\Services;

use CourierFlow\Repositories\StatsRepository;
use CourierFlow\Repositories\UserRepository;
use CourierFlow\Support\LogisticsException;

/** Admin panel: staff account governance and the system-wide overview (users, fleet, orders). */
final class AdminService {
    public function __construct(private UserRepository $users, private StatsRepository $stats, private OrderService $orders) {}

    public function listStaff(): array {
        return array_map(fn($u) => AccountService::view($u) + [
            'approved_by' => $u['approved_by_name'] ? "{$u['approved_by_name']} ({$u['approved_by_email']})" : null,
        ], $this->users->findByRole('staff'));
    }

    /** Creates a staff account with a one-time password that the admin hands over (the login module can change it). */
    public function createStaff(int $adminId, array $in): array {
        $p = AccountService::validateProfile($this->users, $in, null);
        $password = bin2hex(random_bytes(5));
        $id = $this->users->create($p + ['password_hash' => password_hash($password, PASSWORD_DEFAULT), 'role' => 'staff', 'approval_status' => 'Pending']);
        $this->users->setDepartment($id, $p['department']);
        $this->applyApproval($adminId, $id, (string)($in['approval_status'] ?? 'Pending'));
        return ['staff' => $this->findStaff($id), 'temporary_password' => $password];
    }

    public function updateStaff(int $adminId, int $staffId, array $in): array {
        $this->findStaff($staffId);
        $this->users->updateProfile($staffId, AccountService::validateProfile($this->users, $in, $staffId));
        if (isset($in['approval_status'])) $this->applyApproval($adminId, $staffId, (string)$in['approval_status']);
        return $this->findStaff($staffId);
    }

    public function setStaffApproval(int $adminId, int $staffId, string $status): array {
        $this->findStaff($staffId);
        $this->applyApproval($adminId, $staffId, $status);
        return $this->findStaff($staffId);
    }

    public function deleteStaff(int $staffId): array {
        $this->findStaff($staffId);
        try {
            $this->users->delete($staffId);
        } catch (\PDOException) {
            throw LogisticsException::conflict('This staff member already has records in the system. Reject the account instead of deleting it.');
        }
        return ['deleted' => true];
    }

    private function applyApproval(int $adminId, int $staffId, string $status): void {
        if ($status === 'Pending') { $this->users->resetApproval($staffId); return; }
        if (!in_array($status, ['Approved', 'Rejected'], true)) throw LogisticsException::invalid('Approval status must be Pending, Approved or Rejected');
        $current = $this->users->findById($staffId);
        if ($current['approval_status'] !== $status) $this->users->setApproval($staffId, $status, $adminId);
    }

    private function findStaff(int $id): array {
        foreach ($this->listStaff() as $s) if ($s['id'] === $id) return $s;
        throw LogisticsException::notFound('Staff member');
    }

    /** Numbers for the Operational KPIs and System Analytics sections + the route table. */
    public function overview(): array {
        $roles = [];
        foreach (['client', 'courier', 'staff', 'admin'] as $r) $roles[$r] = ['total' => 0, 'Approved' => 0, 'Pending' => 0, 'Rejected' => 0];
        foreach ($this->users->countByRoleAndApproval() as $row) {
            $roles[$row['role']][$row['approval_status']] = (int)$row['total'];
            $roles[$row['role']]['total'] += (int)$row['total'];
        }
        return [
            'users' => $roles,
            'vehicles' => $this->stats->vehicleCounts(),
            'order_value' => $this->stats->orderValue(),
            'orders' => $this->orders->listAll(),
        ];
    }
}
