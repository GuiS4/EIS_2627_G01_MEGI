<?php
declare(strict_types=1);
require_once __DIR__ . '/../scripts/csv_common.php';
$root = dirname(__DIR__);
$expected = ['users'=>2,'staff'=>1,'vehicles'=>1,'orders'=>1];
foreach ($expected as $type => $n) {
    $records = csv_read($root . "/database/samples/{$type}.csv", $type);
    if (count($records) !== $n) throw new RuntimeException("Wrong count for {$type}");
    echo "PASS: {$type} sample {$n} row(s) validated\n";
}
$invalid = csv_validate(...);
$bad = ['client_email'=>'not-email','origin_address'=>'A','destination_address'=>'B','origin_lat'=>'0','origin_lng'=>'0','destination_lat'=>'0','destination_lng'=>'0','distance_km'=>'0','declared_weight_kg'=>'1','volume_m3'=>'1'];
try {
    $invalid('orders', $bad);
    throw new RuntimeException('Invalid email unexpectedly accepted');
} catch (InvalidArgumentException $expectedException) { echo "PASS: invalid order email rejected\n"; }
foreach (['users', 'staff', 'vehicles', 'orders'] as $type) {
    if (!csv_headers($type) || !csv_headers($type, true)) throw new RuntimeException('Header missing');
}
echo "ALL CSV VALIDATION TESTS PASSED (no database writes)\n";
