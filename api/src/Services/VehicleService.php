<?php
declare(strict_types=1);
namespace CourierFlow\Services;

use CourierFlow\Repositories\UserRepository;
use CourierFlow\Repositories\VehicleRepository;
use CourierFlow\Support\LogisticsException;
use DateTimeImmutable;

/**
 * Business logic for the shared fleet pool: vehicle CRUD, document validation, and staff/admin approval.
 */
final class VehicleService {
    private const ALLOWED_DOC_PATTERN = '/^[^\/\\\\]{1,250}\.(pdf|png|jpe?g)$/i';

    public function __construct(
        private VehicleRepository $vehicles,
        private UserRepository $users,
    ) {}

    public function listTypes(): array {
        return array_map(fn($t) => [
            'id' => (int)$t['id'],
            'name' => $t['name'],
            'max_weight_kg' => (float)$t['max_weight_kg'],
            'max_volume_m3' => (float)$t['max_volume_m3'],
        ], $this->vehicles->findAllTypes());
    }

    public function listAll(): array {
        return array_map([self::class, 'view'], $this->vehicles->findAllWithDetails());
    }

    public function get(int $id): array {
        $row = $this->vehicles->findByIdWithDetails($id) ?? throw LogisticsException::notFound('Vehicle');
        return self::view($row);
    }

    public function create(array $actor, array $in): array {
        $courierId = (int)$actor['id'];
        if (in_array($actor['role'], ['staff', 'admin'], true) && !empty($in['courier_id'])) {
            $target = $this->users->findById((int)$in['courier_id']);
            if (!$target || $target['role'] !== 'courier') {
                throw LogisticsException::invalid('Assigned courier_id must refer to an existing courier.');
            }
            $courierId = (int)$target['id'];
        }

        $validated = $this->validate($in, null);
        $id = $this->vehicles->create($validated + ['courier_id' => $courierId]);
        return self::view($this->vehicles->findByIdWithDetails($id));
    }

    public function update(array $actor, int $id, array $in): array {
        $existing = $this->vehicles->findByIdWithDetails($id) ?? throw LogisticsException::notFound('Vehicle');
        $isManager = in_array($actor['role'], ['staff', 'admin'], true);
        if (!$isManager && (int)$existing['courier_id'] !== (int)$actor['id']) {
            throw LogisticsException::forbidden('You can only update vehicles you submitted.');
        }

        // Allow partial updates (e.g., renewing only certificate dates and document names)
        $merged = [
            'vehicle_type_id' => $in['vehicle_type_id'] ?? null,
            'vehicle_type' => $in['vehicle_type'] ?? ($in['type_name'] ?? $existing['vehicle_type']),
            'model' => $in['model'] ?? $existing['model'],
            'license_plate' => $in['license_plate'] ?? $existing['license_plate'],
            'insurance_expiry_date' => $in['insurance_expiry_date'] ?? $existing['insurance_expiry_date'],
            'inspection_expiry_date' => $in['inspection_expiry_date'] ?? $existing['inspection_expiry_date'],
            'insurance_document_name' => $in['insurance_document_name'] ?? ($in['insurance_expiry_doc'] ?? $existing['insurance_document_name']),
            'inspection_document_name' => $in['inspection_document_name'] ?? ($in['inspection_expiry_doc'] ?? $existing['inspection_document_name']),
        ];

        $validated = $this->validate($merged, $id);
        $this->vehicles->update($id, $validated);
        return self::view($this->vehicles->findByIdWithDetails($id));
    }

    public function setApproval(array $reviewer, int $id, string $status): array {
        if (!in_array($reviewer['role'], ['staff', 'admin'], true)) {
            throw LogisticsException::forbidden('Only Staff or Admin can approve or reject vehicles.');
        }
        $existing = $this->vehicles->findByIdWithDetails($id) ?? throw LogisticsException::notFound('Vehicle');
        if ($status === 'Approved') {
            $today = (new DateTimeImmutable('today'))->format('Y-m-d');
            if ($existing['insurance_expiry_date'] < $today || $existing['inspection_expiry_date'] < $today) {
                throw LogisticsException::invalid(
                    'Cannot approve a vehicle with an expired insurance or inspection certificate. Update the certificates first.'
                );
            }
        }
        $this->vehicles->setApproval($id, $status, (int)$reviewer['id']);
        return self::view($this->vehicles->findByIdWithDetails($id));
    }

    public function delete(array $actor, int $id): array {
        $existing = $this->vehicles->findByIdWithDetails($id) ?? throw LogisticsException::notFound('Vehicle');
        $isManager = in_array($actor['role'], ['staff', 'admin'], true);
        if (!$isManager && (int)$existing['courier_id'] !== (int)$actor['id']) {
            throw LogisticsException::forbidden('Only the courier who submitted this vehicle or Staff/Admin can delete it.');
        }
        if ($this->vehicles->hasRoutes($id)) {
            throw LogisticsException::conflict('This vehicle cannot be deleted because it is assigned to existing delivery routes.');
        }
        $this->vehicles->delete($id);
        return ['deleted' => $id];
    }

    private function validate(array $in, ?int $exceptId): array {
        $typeKey = $in['vehicle_type_id'] ?? ($in['vehicle_type'] ?? ($in['type_name'] ?? ''));
        $type = ($typeKey !== '' && $typeKey !== null) ? $this->vehicles->findTypeByNameOrId($typeKey) : null;
        if (!$type) {
            throw LogisticsException::invalid('Select a valid vehicle type (Bike, Moto, Van, or Truck).');
        }

        $model = trim((string)($in['model'] ?? ''));
        if ($model === '' || mb_strlen($model) > 140) {
            throw LogisticsException::invalid('Vehicle model is required (max 140 characters).');
        }

        $plate = strtoupper(trim((string)($in['license_plate'] ?? '')));
        if ($plate === '' || mb_strlen($plate) > 32 || !preg_match('/^[A-Z0-9 -]{3,32}$/', $plate)) {
            throw LogisticsException::invalid('Enter a valid license plate (3-32 letters, digits, spaces, or dashes).');
        }
        if ($this->vehicles->isLicensePlateTaken($plate, $exceptId)) {
            throw LogisticsException::conflict('This license plate is already registered.');
        }

        $insuranceDate = $this->assertIsoDate((string)($in['insurance_expiry_date'] ?? ''), 'Insurance expiry date');
        $inspectionDate = $this->assertIsoDate((string)($in['inspection_expiry_date'] ?? ''), 'Inspection expiry date');

        $insuranceDoc = trim((string)($in['insurance_document_name'] ?? ($in['insurance_expiry_doc'] ?? '')));
        $inspectionDoc = trim((string)($in['inspection_document_name'] ?? ($in['inspection_expiry_doc'] ?? '')));
        if (!preg_match(self::ALLOWED_DOC_PATTERN, $insuranceDoc) || !preg_match(self::ALLOWED_DOC_PATTERN, $inspectionDoc)) {
            throw LogisticsException::invalid('Insurance and inspection certificates must be PDF, JPG, or PNG filenames.');
        }

        return [
            'vehicle_type_id' => (int)$type['id'],
            'model' => $model,
            'license_plate' => $plate,
            'insurance_expiry_date' => $insuranceDate,
            'inspection_expiry_date' => $inspectionDate,
            'insurance_document_name' => $insuranceDoc,
            'inspection_document_name' => $inspectionDoc,
        ];
    }

    private function assertIsoDate(string $value, string $label): string {
        $v = trim($value);
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        if (!$dt || $dt->format('Y-m-d') !== $v) {
            throw LogisticsException::invalid("{$label} must be a valid date (YYYY-MM-DD).");
        }
        return $v;
    }

    public static function view(array $v): array {
        $today = (new DateTimeImmutable('today'))->format('Y-m-d');
        $validDocs = $v['insurance_expiry_date'] >= $today && $v['inspection_expiry_date'] >= $today;
        return [
            'id' => (int)$v['id'],
            'courier_id' => (int)$v['courier_id'],
            'submitted_by_courier_name' => $v['courier_name'] ?? null,
            'submitted_by_courier_email' => $v['courier_email'] ?? null,
            'vehicle_type_id' => (int)$v['vehicle_type_id'],
            'vehicle_type' => $v['vehicle_type'],
            'type_name' => $v['vehicle_type'],
            'model' => $v['model'],
            'license_plate' => $v['license_plate'],
            'max_weight_kg' => (float)$v['max_weight_kg'],
            'max_volume_m3' => (float)$v['max_volume_m3'],
            'insurance_expiry_date' => $v['insurance_expiry_date'],
            'inspection_expiry_date' => $v['inspection_expiry_date'],
            'insurance_document_name' => $v['insurance_document_name'],
            'inspection_document_name' => $v['inspection_document_name'],
            'approval_status' => $v['approval_status'],
            'approved_by' => $v['approved_by'] !== null ? (int)$v['approved_by'] : null,
            'approved_by_name' => $v['approved_by_name'] ?? null,
            'approved_by_email' => $v['approved_by_email'] ?? null,
            'certificates_valid' => $validDocs,
            'created_at' => $v['created_at'] ?? null,
        ];
    }
}
