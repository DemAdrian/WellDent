<?php

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $c = config('db');
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $c['host'], $c['port'], $c['name']);
        $pdo = new PDO($dsn, $c['user'], $c['pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        // Keep NOW()/CURDATE() in the clinic's timezone.
        $pdo->exec("SET time_zone = '" . (new DateTime())->format('P') . "'");
        upgrade_schema($pdo);
    }
    return $pdo;
}

/**
 * Brings databases made with older versions up to database/schema.sql. One query reads the
 * columns that matter, so an up-to-date database costs almost nothing per page; anything missing
 * is added on first use. Skipped while the tables don't exist yet (auth/setup.php says so).
 */
function upgrade_schema(PDO $pdo): void
{
    $columns = [];
    $rows = $pdo->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('users', 'patients', 'treatments', 'payments', 'reminders')");
    foreach ($rows as $row) {
        $columns[strtolower($row['TABLE_NAME'])][strtolower($row['COLUMN_NAME'])] = true;
    }
    if (count($columns) < 5) {
        return; // not installed yet
    }

    // Billing entries can be voided.
    foreach (['treatments', 'payments'] as $table) {
        if (!isset($columns[$table]['voided_at'])) {
            $pdo->exec("ALTER TABLE $table ADD voided_at DATETIME NULL, ADD voided_by INT UNSIGNED NULL, ADD void_reason VARCHAR(255) NULL");
        }
    }
    // Users' recovery email, for forgot-password links.
    if (!isset($columns['users']['email'])) {
        $pdo->exec('ALTER TABLE users ADD email VARCHAR(190) NULL UNIQUE AFTER username');
    }
    // The paper Patient Information Record's fields.
    ensure_patient_record_columns($pdo, array_keys($columns['patients']));
    // Metrobank and BPI payments (Maya, card and bank transfer stay for older payments).
    $methodType = (string) $pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'method'")->fetchColumn();
    if ($methodType !== '' && !str_contains($methodType, "'bpi'")) {
        $pdo->exec("ALTER TABLE payments MODIFY method ENUM('metrobank','bpi','cash','gcash','maya','card','bank','other') NOT NULL DEFAULT 'cash'");
    }
    // SMS reminders were dropped: their rows and the channel column go.
    if (isset($columns['reminders']['channel'])) {
        $pdo->exec("DELETE FROM reminders WHERE channel = 'sms'");
        $pdo->exec('ALTER TABLE reminders DROP COLUMN channel');
    }
}

function in_transaction(callable $work)
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $result = $work();
        $pdo->commit();
        return $result;
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $ex;
    }
}

function q(string $sql, array $params = []): PDOStatement
{
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

function q_all(string $sql, array $params = []): array
{
    return q($sql, $params)->fetchAll();
}

function q_row(string $sql, array $params = []): ?array
{
    $row = q($sql, $params)->fetch();
    return $row === false ? null : $row;
}

function q_val(string $sql, array $params = [])
{
    $val = q($sql, $params)->fetchColumn();
    return $val === false ? null : $val;
}

/**
 * Derived table with charged / paid / balance per patient.
 * Join as: JOIN ' . BALANCES . ' b ON b.patient_id = p.id
 * A negative balance is a credit. Voided entries don't count.
 */
const BALANCES = "(SELECT p0.id AS patient_id,
        COALESCE(t0.charged, 0) AS charged,
        COALESCE(y0.paid, 0) AS paid,
        COALESCE(t0.charged, 0) - COALESCE(y0.paid, 0) AS balance
    FROM patients p0
    LEFT JOIN (SELECT patient_id, SUM(amount) AS charged FROM treatments WHERE voided_at IS NULL GROUP BY patient_id) t0 ON t0.patient_id = p0.id
    LEFT JOIN (SELECT patient_id, SUM(amount) AS paid FROM payments WHERE voided_at IS NULL GROUP BY patient_id) y0 ON y0.patient_id = p0.id)";

function log_activity(string $action, ?string $entity = null, ?int $entityId = null, ?string $details = null, ?int $userId = null): void
{
    q('INSERT INTO activity_log (user_id, action, entity, entity_id, details) VALUES (?, ?, ?, ?, ?)',
        [$userId ?? current_user()['id'] ?? null, $action, $entity, $entityId, $details !== null ? mb_substr($details, 0, 255) : null]);
}
