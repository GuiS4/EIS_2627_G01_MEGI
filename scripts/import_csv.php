<?php
declare(strict_types=1);
require_once __DIR__ . '/csv_common.php';

$kind = $argv[1] ?? '';
$file = $argv[2] ?? '';
$apply = ($argv[3] ?? '') === '--apply';
if (!in_array($kind, ['users','staff','vehicles','orders'], true) || $file === '' || (isset($argv[3]) && !$apply) || $argc > 4) {
    fwrite(STDERR, "Usage: php scripts/import_csv.php <users|staff|vehicles|orders> <file.csv> [--apply]\n");
    exit(1);
}
try {
    $rows = csv_read($file, $kind);
    $pdo = \CourierFlow\Database::connection();
    $pdo->beginTransaction();
    try {
        // Validate ALL references and uniqueness before commit; even dry-runs execute inserts
        // inside a transaction, and roll them back. No partial data is committed.
        $n = 0;
        foreach ($rows as $row) {
            ++$n;
            try {
                if ($kind === 'users' || $kind === 'staff') {
                    $role = $kind === 'staff' ? 'staff' : $row['role'];
                    $status = $role === 'client' ? 'Approved' : 'Pending';
                    $stmt = $pdo->prepare('INSERT INTO users (name,username,email,password_hash,role,approval_status,department,phone,nif) VALUES (?,?,?,?,?,?,?,?,?)');
                    $stmt->execute([$row['name'], $row['username'], csv_email($row['email']), password_hash($row['password'], PASSWORD_DEFAULT), $role, $status, $row['department'] ?: null, $row['phone'] ?: null, $row['nif'] ?: null]);
                } elseif ($kind === 'vehicles') {
                    $courierId = csv_lookup($pdo, "SELECT id FROM users WHERE email = ? AND role = 'courier'", [csv_email($row['courier_email'])]);
                    $typeId = csv_lookup($pdo, 'SELECT id FROM vehicle_types WHERE name = ?', [$row['vehicle_type']]);
                    $stmt = $pdo->prepare("INSERT INTO vehicles (courier_id,vehicle_type_id,model,license_plate,insurance_expiry_date,inspection_expiry_date,insurance_document_name,inspection_document_name,approval_status) VALUES (?,?,?,?,?,?,?,?,'Pending')");
                    $stmt->execute([$courierId,$typeId,$row['model'],$row['license_plate'],$row['insurance_expiry_date'],$row['inspection_expiry_date'],$row['insurance_document_name'],$row['inspection_document_name']]);
                } else {
                    $clientId = csv_lookup($pdo, "SELECT id FROM users WHERE email = ? AND role = 'client'", [csv_email($row['client_email'])]);
                    $priceQuery = $pdo->query('SELECT base_fee,rate_per_km,rate_per_kg,volumetric_factor FROM pricing_settings WHERE id = 1');
                    $pricing = $priceQuery->fetch(PDO::FETCH_ASSOC);
                    if (!$pricing) throw new RuntimeException('Missing pricing_settings id=1');
                    $chargeableWeight = max((float)$row['declared_weight_kg'], (float)$row['volume_m3']*(float)$pricing['volumetric_factor']);
                    $price = round((float)$pricing['base_fee'] + (float)$row['distance_km']*(float)$pricing['rate_per_km'] + $chargeableWeight*(float)$pricing['rate_per_kg'], 2);
                    $stmt = $pdo->prepare("INSERT INTO orders (client_id,origin_address,destination_address,origin_lat,origin_lng,destination_lat,destination_lng,distance_km,declared_weight_kg,volume_m3,total_price,payment_status,status) VALUES (?,?,?,?,?,?,?,?,?,?,?,'Unpaid','Pending')");
                    $stmt->execute([$clientId,$row['origin_address'],$row['destination_address'],$row['origin_lat'],$row['origin_lng'],$row['destination_lat'],$row['destination_lng'],$row['distance_km'],$row['declared_weight_kg'],$row['volume_m3'],number_format($price, 2, '.', '')]);
                }
            } catch (Throwable $e) { throw new RuntimeException("Record {$n}: " . $e->getMessage(), 0, $e); }
        }
        if ($apply) {
            $pdo->commit();
            echo "APPLIED: {$n} {$kind} record(s) inserted.\n";
        } else {
            $pdo->rollBack();
            echo "DRY RUN PASSED: {$n} {$kind} record(s) validated against MySQL; nothing saved.\n";
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Import failed: ' . $e->getMessage() . "\n");
    exit(1);
}
