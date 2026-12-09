<?php
declare(strict_types=1);
// Extended allowlisted export: existing vehicle_types/pricing_settings preserved.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once __DIR__ . '/csv_common.php';

$kind = $argv[1] ?? '';
$destination = $argv[2] ?? '';
$references = [
    'vehicle_types' => ['SELECT id,name,max_weight_kg,max_volume_m3 FROM vehicle_types ORDER BY id', ['id','name','max_weight_kg','max_volume_m3']],
    'pricing_settings' => ['SELECT id,base_fee,rate_per_km,rate_per_kg,volumetric_factor FROM pricing_settings ORDER BY id', ['id','base_fee','rate_per_km','rate_per_kg','volumetric_factor']],
];
$queries = [
    'users' => "SELECT name,username,email,role,approval_status,department,phone,nif FROM users WHERE role IN ('client','courier') ORDER BY id",
    'staff' => "SELECT name,username,email,role,approval_status,department,phone,nif FROM users WHERE role = 'staff' ORDER BY id",
    'vehicles' => 'SELECT u.email AS courier_email, vt.name AS vehicle_type, v.model,v.license_plate,v.insurance_expiry_date,v.inspection_expiry_date,v.insurance_document_name,v.inspection_document_name,v.approval_status FROM vehicles v JOIN users u ON v.courier_id=u.id JOIN vehicle_types vt ON v.vehicle_type_id=vt.id ORDER BY v.id',
    'orders' => 'SELECT u.email AS client_email,o.origin_address,o.destination_address,o.origin_lat,o.origin_lng,o.destination_lat,o.destination_lng,o.distance_km,o.declared_weight_kg,o.volume_m3,o.total_price,o.payment_status,o.status FROM orders o JOIN users u ON o.client_id=u.id ORDER BY o.id',
];
if ((!isset($queries[$kind]) && !isset($references[$kind])) || $destination === '' || $argc !== 3) {
    fwrite(STDERR, "Usage: php scripts/export_csv.php <users|staff|vehicles|orders|vehicle_types|pricing_settings> <output.csv>\n"); exit(1);
}
if (file_exists($destination)) { fwrite(STDERR, "Refusing to overwrite: {$destination}\n"); exit(1); }
try {
    $pdo = \CourierFlow\Database::connection();
    [$sql, $headers] = isset($references[$kind]) ? $references[$kind] : [$queries[$kind], csv_headers($kind, true)];
    $stmt = $pdo->query($sql);
    $fh = fopen($destination, 'x');
    if ($fh === false) throw new RuntimeException('Cannot create destination file');
    $success = false;
    try {
        fputcsv($fh, $headers, ',', '"', '');
        $count = 0;
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $cells = [];
            foreach ($headers as $key) {
                $value = (string)($row[$key] ?? '');
                // Neutralize spreadsheet formula injection in text cells (including leading whitespace).
                if (preg_match('/^\s*[=+@\-]/u', $value) && !is_numeric($value)) $value = "'" . $value;
                $cells[] = $value;
            }
            fputcsv($fh, $cells, ',', '"', '');
            ++$count;
        }
        $success = true;
    } finally {
        fclose($fh);
        if (!$success) @unlink($destination);
    }
    echo "Export complete: {$count} {$kind} rows in {$destination}\n";
} catch (Throwable $e) { fwrite(STDERR, 'Export failed: '.$e->getMessage()."\n"); exit(1); }
