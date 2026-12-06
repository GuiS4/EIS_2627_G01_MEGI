<?php
declare(strict_types=1);
namespace CourierFlow\Repositories;

use PDO;
use InvalidArgumentException;

final class VehicleRepository {
    public function __construct(private PDO $pdo) {}

    public function findById(int $id): ?array {
        $stmt = $this->pdo->prepare('SELECT v.*, t.name AS vehicle_type, t.max_weight_kg, t.max_volume_m3 FROM vehicles v JOIN vehicle_types t ON t.id = v.vehicle_type_id WHERE v.id = :id');
        $stmt->execute(['id' => $id]);
        return $stmt->fetch() ?: null;
    }

    public function findByCourier(int $courierId): array {
        $stmt = $this->pdo->prepare('SELECT v.*, t.name AS vehicle_type, t.max_weight_kg, t.max_volume_m3 FROM vehicles v JOIN vehicle_types t ON t.id = v.vehicle_type_id WHERE v.courier_id = :courier_id ORDER BY v.id DESC');
        $stmt->execute(['courier_id' => $courierId]);
        return $stmt->fetchAll();
    }

    public function create(array $data): int {
        $required = ['courier_id', 'vehicle_type_id', 'model', 'license_plate', 'insurance_expiry_date', 'inspection_expiry_date', 'insurance_document_name', 'inspection_document_name'];
        foreach ($required as $field) {
            if (!isset($data[$field]) || $data[$field] === '') {
                throw new InvalidArgumentException("Missing vehicle field: $field");
            }
        }
        $stmt = $this->pdo->prepare('INSERT INTO vehicles (courier_id, vehicle_type_id, model, license_plate, insurance_expiry_date, inspection_expiry_date, insurance_document_name, inspection_document_name) VALUES (:courier_id, :vehicle_type_id, :model, :license_plate, :insurance_expiry_date, :inspection_expiry_date, :insurance_document_name, :inspection_document_name)');
        $stmt->execute(array_intersect_key($data, array_flip($required)));
        return (int)$this->pdo->lastInsertId();
    }

    public function setApproval(int $vehicleId, string $status, int $reviewerId): bool {
        if (!in_array($status, ['Approved','Rejected'], true)) {
            throw new InvalidArgumentException('Invalid approval status');
        }
        $stmt = $this->pdo->prepare('UPDATE vehicles SET approval_status = :status, approved_by = :reviewer WHERE id = :id');
        $stmt->execute(['status' => $status, 'reviewer' => $reviewerId, 'id' => $vehicleId]);
        return $stmt->rowCount() > 0;
    }

    // The BLL must also ensure the courier is approved and eligible for allocation.
    public function findEligibleForCourier(int $courierId): array {
        $stmt = $this->pdo->prepare("SELECT v.*, t.name AS vehicle_type, t.max_weight_kg, t.max_volume_m3 FROM vehicles v JOIN vehicle_types t ON t.id = v.vehicle_type_id WHERE v.courier_id = :courier AND v.approval_status = 'Approved' AND v.insurance_expiry_date >= CURRENT_DATE() AND v.inspection_expiry_date >= CURRENT_DATE()");
        $stmt->execute(['courier' => $courierId]);
        return $stmt->fetchAll();
    }


    // Sprint 1 uses a shared vehicle pool: any approved vehicle with valid documents can be used by any courier.
    public function findUsable(): array {
        return $this->pdo->query("SELECT v.*, t.name AS vehicle_type, t.max_weight_kg, t.max_volume_m3,
                EXISTS (SELECT 1 FROM routes r WHERE r.vehicle_id = v.id AND r.status IN ('Initiated','In Progress')) AS in_use
            FROM vehicles v JOIN vehicle_types t ON t.id = v.vehicle_type_id
            WHERE v.approval_status = 'Approved' AND v.insurance_expiry_date >= CURRENT_DATE() AND v.inspection_expiry_date >= CURRENT_DATE()
            ORDER BY t.max_weight_kg, v.id")->fetchAll();
    }

    // ---------------------------------------------------------------------
    // Core API — Vehicles CRUD & Fleet Governance
    // ---------------------------------------------------------------------

    public function findAllTypes(): array {
        return $this->pdo->query('SELECT id, name, max_weight_kg, max_volume_m3 FROM vehicle_types ORDER BY max_weight_kg ASC, id ASC')->fetchAll();
    }

    public function findTypeByNameOrId(string|int $value): ?array {
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            $stmt = $this->pdo->prepare('SELECT id, name, max_weight_kg, max_volume_m3 FROM vehicle_types WHERE id = :id');
            $stmt->execute(['id' => (int)$value]);
            return $stmt->fetch() ?: null;
        }
        $stmt = $this->pdo->prepare('SELECT id, name, max_weight_kg, max_volume_m3 FROM vehicle_types WHERE LOWER(name) = LOWER(:name)');
        $stmt->execute(['name' => trim($value)]);
        return $stmt->fetch() ?: null;
    }

    public function findAllWithDetails(): array {
        return $this->pdo->query('SELECT v.*, t.name AS vehicle_type, t.max_weight_kg, t.max_volume_m3,
                u.name AS courier_name, u.email AS courier_email,
                a.name AS approved_by_name, a.email AS approved_by_email
            FROM vehicles v
            JOIN vehicle_types t ON t.id = v.vehicle_type_id
            JOIN users u ON u.id = v.courier_id
            LEFT JOIN users a ON a.id = v.approved_by
            ORDER BY v.created_at DESC, v.id DESC')->fetchAll();
    }

    public function findByIdWithDetails(int $id): ?array {
        $stmt = $this->pdo->prepare('SELECT v.*, t.name AS vehicle_type, t.max_weight_kg, t.max_volume_m3,
                u.name AS courier_name, u.email AS courier_email,
                a.name AS approved_by_name, a.email AS approved_by_email
            FROM vehicles v
            JOIN vehicle_types t ON t.id = v.vehicle_type_id
            JOIN users u ON u.id = v.courier_id
            LEFT JOIN users a ON a.id = v.approved_by
            WHERE v.id = :id');
        $stmt->execute(['id' => $id]);
        return $stmt->fetch() ?: null;
    }

    public function isLicensePlateTaken(string $plate, ?int $exceptId = null): bool {
        $stmt = $this->pdo->prepare('SELECT 1 FROM vehicles WHERE UPPER(license_plate) = UPPER(:plate) AND id <> :id LIMIT 1');
        $stmt->execute(['plate' => trim($plate), 'id' => $exceptId ?? 0]);
        return (bool)$stmt->fetchColumn();
    }

    public function update(int $id, array $data): bool {
        $stmt = $this->pdo->prepare('UPDATE vehicles
            SET vehicle_type_id = :vehicle_type_id,
                model = :model,
                license_plate = :license_plate,
                insurance_expiry_date = :insurance_expiry_date,
                inspection_expiry_date = :inspection_expiry_date,
                insurance_document_name = :insurance_document_name,
                inspection_document_name = :inspection_document_name
            WHERE id = :id');
        $stmt->execute([
            'vehicle_type_id' => (int)$data['vehicle_type_id'],
            'model' => $data['model'],
            'license_plate' => $data['license_plate'],
            'insurance_expiry_date' => $data['insurance_expiry_date'],
            'inspection_expiry_date' => $data['inspection_expiry_date'],
            'insurance_document_name' => $data['insurance_document_name'],
            'inspection_document_name' => $data['inspection_document_name'],
            'id' => $id,
        ]);
        return $stmt->rowCount() > 0;
    }

    public function hasRoutes(int $vehicleId): bool {
        $stmt = $this->pdo->prepare('SELECT 1 FROM routes WHERE vehicle_id = :id LIMIT 1');
        $stmt->execute(['id' => $vehicleId]);
        return (bool)$stmt->fetchColumn();
    }

    public function delete(int $id): bool {
        $stmt = $this->pdo->prepare('DELETE FROM vehicles WHERE id = :id');
        $stmt->execute(['id' => $id]);
        return $stmt->rowCount() === 1;
    }
}
