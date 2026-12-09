<?php
declare(strict_types=1);

// CSV utilities are restricted to CLI execution. No public HTTP endpoint is added.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once __DIR__ . '/../api/src/bootstrap.php';

function csv_headers(string $kind, bool $forExport = false): array {
    return match ($kind) {
        'users' => $forExport
            ? ['name','username','email','role','approval_status','department','phone','nif']
            : ['name','username','email','password','role','department','phone','nif'],
        'staff' => $forExport
            ? ['name','username','email','role','approval_status','department','phone','nif']
            : ['name','username','email','password','department','phone','nif'],
        'vehicles' => $forExport
            ? ['courier_email','vehicle_type','model','license_plate','insurance_expiry_date','inspection_expiry_date','insurance_document_name','inspection_document_name','approval_status']
            : ['courier_email','vehicle_type','model','license_plate','insurance_expiry_date','inspection_expiry_date','insurance_document_name','inspection_document_name'],
        'orders' => $forExport
            ? ['client_email','origin_address','destination_address','origin_lat','origin_lng','destination_lat','destination_lng','distance_km','declared_weight_kg','volume_m3','total_price','payment_status','status']
            : ['client_email','origin_address','destination_address','origin_lat','origin_lng','destination_lat','destination_lng','distance_km','declared_weight_kg','volume_m3'],
        default => throw new InvalidArgumentException('Unknown type; expected users|staff|vehicles|orders'),
    };
}
function csv_valid_text(string $v, string $label, int $max, bool $required = true): string {
    $v = trim($v);
    if (($required && $v === '') || strlen($v) > $max || str_contains($v, "\0")) throw new InvalidArgumentException("Invalid {$label}");
    return $v;
}
function csv_email(string $v): string {
    $v = strtolower(csv_valid_text($v, 'email', 190));
    if (!filter_var($v, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Invalid email');
    return $v;
}
function csv_decimal(string $v, string $label, int $scale, float $min, float $max): string {
    if (!preg_match('/^-?\d+(?:\.\d+)?$/D', $v)) throw new InvalidArgumentException("Invalid {$label}");
    $parts = explode('.', $v, 2);
    if (isset($parts[1]) && strlen($parts[1]) > $scale) throw new InvalidArgumentException("Too many decimals: {$label}");
    $num = (float)$v;
    if (!is_finite($num) || $num < $min || $num > $max) throw new InvalidArgumentException("Out of range: {$label}");
    return $v;
}
function csv_date(string $v, string $label): string {
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
    if ($dt === false || $dt->format('Y-m-d') !== $v) throw new InvalidArgumentException("Invalid {$label}; expected YYYY-MM-DD");
    return $v;
}
function csv_read(string $path, string $kind): array {
    if (!is_file($path) || !is_readable($path)) throw new RuntimeException("CSV file not found or unreadable: {$path}");
    if (filesize($path) > 5_000_000) throw new RuntimeException('CSV too large (5MB limit)');
    $fh = fopen($path, 'rb');
    if ($fh === false) throw new RuntimeException('Cannot open CSV');
    try {
        $expected = csv_headers($kind);
        $header = fgetcsv($fh, 0, ',', '"', '');
        if (is_array($header)) $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$header[0]);
        if ($header !== $expected) throw new RuntimeException('Expected header: ' . implode(',', $expected));
        $result = [];
        $line = 1;
        while (($cells = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            ++$line;
            if ($cells === [null]) continue;
            if (count($cells) !== count($expected)) throw new RuntimeException("Line {$line}: wrong number of columns");
            if (count($result) >= 5000) throw new RuntimeException('Maximum 5000 records');
            $row = array_combine($expected, array_map('trim', $cells));
            try { csv_validate($kind, $row); } catch (Throwable $e) { throw new RuntimeException("Line {$line}: " . $e->getMessage(), 0, $e); }
            $result[] = $row;
        }
        if (!$result) throw new RuntimeException('CSV contains no records');
        return $result;
    } finally { fclose($fh); }
}
function csv_validate(string $kind, array $r): void {
    if ($kind === 'users' || $kind === 'staff') {
        csv_valid_text($r['name'], 'name', 160);
        if (!preg_match('/^[a-zA-Z0-9_.-]{3,100}$/D', $r['username'])) throw new InvalidArgumentException('Invalid username');
        csv_email($r['email']);
        if (strlen($r['password']) < 8 || strlen($r['password']) > 72) throw new InvalidArgumentException('Password must be 8–72 bytes');
        if ($kind === 'users' && !in_array($r['role'], ['client','courier'], true)) throw new InvalidArgumentException('Users import allows only client or courier; use staff import for staff');
        csv_valid_text($r['department'], 'department', 80, false);
        csv_valid_text($r['phone'], 'phone', 40, false);
        csv_valid_text($r['nif'], 'nif', 20, false);
    } elseif ($kind === 'vehicles') {
        csv_email($r['courier_email']);
        csv_valid_text($r['vehicle_type'], 'vehicle_type', 60);
        csv_valid_text($r['model'], 'model', 140);
        csv_valid_text($r['license_plate'], 'license_plate', 32);
        csv_date($r['insurance_expiry_date'], 'insurance_expiry_date');
        csv_date($r['inspection_expiry_date'], 'inspection_expiry_date');
        csv_valid_text($r['insurance_document_name'], 'insurance_document_name', 255);
        csv_valid_text($r['inspection_document_name'], 'inspection_document_name', 255);
    } else {
        csv_email($r['client_email']);
        csv_valid_text($r['origin_address'], 'origin_address', 255);
        csv_valid_text($r['destination_address'], 'destination_address', 255);
        csv_decimal($r['origin_lat'], 'origin_lat', 7, -90, 90);
        csv_decimal($r['destination_lat'], 'destination_lat', 7, -90, 90);
        csv_decimal($r['origin_lng'], 'origin_lng', 7, -180, 180);
        csv_decimal($r['destination_lng'], 'destination_lng', 7, -180, 180);
        csv_decimal($r['distance_km'], 'distance_km', 3, 0, 99999999);
        csv_decimal($r['declared_weight_kg'], 'declared_weight_kg', 3, 0.001, 99999999);
        csv_decimal($r['volume_m3'], 'volume_m3', 5, 0.00001, 9999999);
    }
}
function csv_lookup(PDO $pdo, string $sql, array $params): int {
    $q = $pdo->prepare($sql);
    $q->execute($params);
    $value = $q->fetchColumn();
    if ($value === false) throw new RuntimeException('Missing or incompatible reference: ' . implode(', ', $params));
    return (int)$value;
}
