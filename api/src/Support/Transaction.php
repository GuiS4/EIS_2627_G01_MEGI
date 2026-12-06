<?php
declare(strict_types=1);
namespace CourierFlow\Support;

use PDO;
use Throwable;

// Runs a block of code inside one database transaction: either every write succeeds or none is kept.
// If a transaction is already open (e.g. inside a test), the block simply joins it.
final class Transaction {
    public static function run(PDO $pdo, callable $work): mixed {
        if ($pdo->inTransaction()) return $work();
        $pdo->beginTransaction();
        try {
            $result = $work();
            $pdo->commit();
            return $result;
        } catch (Throwable $error) {
            $pdo->rollBack();
            throw $error;
        }
    }
}
