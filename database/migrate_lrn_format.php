<?php
/**
 * Safely normalise legacy non-LRN identifiers to a unique 12-digit format.
 * Valid future 13-digit LRNs are preserved unchanged.
 *
 * Generated values use 9900########, where ######## is the immutable students.ID
 * padded to eight digits. They are system-format identifiers, not a claim that
 * the value was issued by DepEd. The original value remains permanently
 * traceable in student_lrn_migrations.
 *
 * Run: C:\xampp\php\php.exe database\migrate_lrn_format.php --apply
 * Run without --apply to review the planned mapping only.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../config/db_conn.php';

$apply = in_array('--apply', $argv ?? [], true);
$invalid = $conn->query(
    "SELECT ID, STUDENT_ID, STUDENT_NAME
       FROM students
      WHERE STUDENT_ID NOT REGEXP '^[0-9]{12,13}$'
      ORDER BY ID",
)->fetch_all(MYSQLI_ASSOC);

if (!$invalid) {
    echo "No malformed LRNs found.\n";
    exit(0);
}

$mappings = [];
foreach ($invalid as $student) {
    $id = (int) $student['ID'];
    if ($id < 1 || $id > 99999999) {
        throw new RuntimeException('Student database ID ' . $id . ' cannot be represented in the generated 12-digit range.');
    }
    $newLrn = '9900' . str_pad((string) $id, 8, '0', STR_PAD_LEFT);
    if (!preg_match('/^\d{12}$/', $newLrn)) {
        throw new RuntimeException('Generated LRN format is invalid for student record ' . $id . '.');
    }
    $mappings[] = [
        'id' => $id,
        'old' => (string) $student['STUDENT_ID'],
        'new' => $newLrn,
        'name' => (string) $student['STUDENT_NAME'],
    ];
}

$newValues = array_column($mappings, 'new');
if (count($newValues) !== count(array_unique($newValues))) {
    throw new RuntimeException('Generated LRN collision detected. No changes were made.');
}

$conflictPlaceholders = implode(',', array_fill(0, count($newValues), '?'));
$conflict = $conn->prepare("SELECT STUDENT_ID FROM students WHERE STUDENT_ID IN ({$conflictPlaceholders})");
$types = str_repeat('s', count($newValues));
$conflict->bind_param($types, ...$newValues);
$conflict->execute();
if ($conflict->get_result()->num_rows) {
    throw new RuntimeException('A generated LRN already exists. No changes were made.');
}

foreach ($mappings as $mapping) {
    echo ($apply ? 'Migrating ' : 'Would migrate ') . $mapping['old'] . ' -> ' . $mapping['new'] . ' | ' . $mapping['name'] . "\n";
}
if (!$apply) {
    echo count($mappings) . " malformed LRNs would be migrated. Re-run with --apply to make changes.\n";
    exit(0);
}

$conn->query(
    "CREATE TABLE IF NOT EXISTS student_lrn_migrations (
        MIGRATION_ID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        STUDENT_DATABASE_ID INT NOT NULL,
        OLD_STUDENT_ID VARCHAR(80) NOT NULL,
        NEW_STUDENT_ID VARCHAR(13) NOT NULL,
        MIGRATION_METHOD VARCHAR(80) NOT NULL,
        MIGRATED_AT TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY unique_lrn_migration_student (STUDENT_DATABASE_ID),
        UNIQUE KEY unique_lrn_migration_new (NEW_STUDENT_ID)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
);

// These columns store the editable LRN. student_face_references.STUDENT_ID is
// deliberately excluded: it stores the stable numeric students.ID key.
$referenceTables = [
    'attendance',
    'attendance_scan_events',
    'school_year_rollover_students',
    'student_graduation_approvals',
    'student_promotion_decisions',
    'student_retention_requests',
    'student_school_history',
    'student_status_history',
    'student_subject_results',
];

$conn->begin_transaction();
try {
    $audit = $conn->prepare(
        "INSERT INTO student_lrn_migrations
            (STUDENT_DATABASE_ID, OLD_STUDENT_ID, NEW_STUDENT_ID, MIGRATION_METHOD)
         VALUES (?, ?, ?, 'system_format_9900_series')
         ON DUPLICATE KEY UPDATE OLD_STUDENT_ID=VALUES(OLD_STUDENT_ID), NEW_STUDENT_ID=VALUES(NEW_STUDENT_ID)",
    );
    $updateStudent = $conn->prepare('UPDATE students SET STUDENT_ID=? WHERE ID=? AND STUDENT_ID=?');
    $updates = [];
    foreach ($referenceTables as $table) {
        $updates[$table] = $conn->prepare("UPDATE `{$table}` SET STUDENT_ID=? WHERE STUDENT_ID=?");
    }

    foreach ($mappings as $mapping) {
        $id = $mapping['id'];
        $old = $mapping['old'];
        $new = $mapping['new'];
        $audit->bind_param('iss', $id, $old, $new);
        if (!$audit->execute()) throw new RuntimeException('Could not save the LRN migration audit record.');
        foreach ($updates as $update) {
            $update->bind_param('ss', $new, $old);
            if (!$update->execute()) throw new RuntimeException('Could not migrate a linked LRN record.');
        }
        $updateStudent->bind_param('sis', $new, $id, $old);
        if (!$updateStudent->execute() || $updateStudent->affected_rows !== 1) {
            throw new RuntimeException('Could not migrate student record ' . $id . '.');
        }
    }
    $conn->commit();
    echo count($mappings) . " malformed LRNs migrated successfully.\n";
} catch (Throwable $error) {
    $conn->rollback();
    throw $error;
}
