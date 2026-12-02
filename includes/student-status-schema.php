<?php
/**
 * Additive schema and policy helpers for student exits and graduation approval.
 * These helpers never remove student, attendance, or academic data.
 */
function ensureStudentStatusManagementSchema(mysqli $conn): void
{
    $conn->query("CREATE TABLE IF NOT EXISTS student_status_history (
        ID BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        STUDENT_RECORD_ID INT NOT NULL,
        STUDENT_ID VARCHAR(50) NOT NULL,
        SCHOOL_YEAR VARCHAR(20) NOT NULL DEFAULT '',
        PREVIOUS_STATUS VARCHAR(20) NOT NULL DEFAULT '',
        NEW_STATUS VARCHAR(20) NOT NULL,
        LEGACY_SOURCE_STATUS VARCHAR(20) NOT NULL DEFAULT '',
        REASON_CATEGORY VARCHAR(80) NOT NULL,
        EXPLANATION VARCHAR(1000) NOT NULL,
        EFFECTIVE_DATE DATE NOT NULL,
        INITIATED_BY VARCHAR(100) NOT NULL,
        APPROVED_BY VARCHAR(100) NOT NULL,
        CREATED_AT TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY IDX_STUDENT_STATUS_HISTORY (STUDENT_ID, EFFECTIVE_DATE, ID),
        KEY IDX_STATUS_EFFECTIVE (NEW_STATUS, EFFECTIVE_DATE)
    ) ENGINE=InnoDB");
    $conn->query("CREATE TABLE IF NOT EXISTS student_graduation_approvals (
        STUDENT_ID VARCHAR(50) NOT NULL,
        SCHOOL_YEAR VARCHAR(20) NOT NULL,
        ELIGIBILITY_FINGERPRINT CHAR(64) NOT NULL,
        STATUS VARCHAR(20) NOT NULL DEFAULT 'Approved',
        APPROVED_BY VARCHAR(100) NOT NULL,
        APPROVED_AT DATETIME NOT NULL,
        REVOKED_BY VARCHAR(100) NULL,
        REVOKED_AT DATETIME NULL,
        REVOCATION_REASON VARCHAR(255) NOT NULL DEFAULT '',
        PRIMARY KEY (STUDENT_ID, SCHOOL_YEAR),
        KEY IDX_GRADUATION_APPROVAL_STATUS (SCHOOL_YEAR, STATUS)
    ) ENGINE=InnoDB");

    foreach ([
        'REASON_CATEGORY' => "VARCHAR(80) NOT NULL DEFAULT ''",
        'FAILED_SUBJECTS_SUMMARY' => "VARCHAR(1000) NOT NULL DEFAULT ''",
        'REVIEW_NOTES' => "VARCHAR(1000) NOT NULL DEFAULT ''",
    ] as $column => $definition) {
        if (!$conn->query("SHOW COLUMNS FROM student_retention_requests LIKE '{$column}'")->num_rows) {
            $conn->query("ALTER TABLE student_retention_requests ADD COLUMN {$column} {$definition}");
        }
    }
    foreach (['REVIEWED_BY' => "VARCHAR(100) NULL", 'REVIEWED_AT' => 'DATETIME NULL'] as $column => $definition) {
        if (!$conn->query("SHOW COLUMNS FROM student_promotion_decisions LIKE '{$column}'")->num_rows) {
            $conn->query("ALTER TABLE student_promotion_decisions ADD COLUMN {$column} {$definition}");
        }
    }
}

function studentExitStatuses(): array
{
    return ['Dropped', 'Transferred', 'Expelled'];
}

function studentCanAttendOn(array $student, string $date): bool
{
    if (($student['ENROLLMENT_STATUS'] ?? 'Enrolled') !== 'Enrolled' || !empty($student['IS_ARCHIVED']) || ($student['STUDENT_STATUS'] ?? 'Active') === 'Pending') return false;
    $effective = (string) ($student['STATUS_EFFECTIVE_DATE'] ?? '');
    return $effective === '' || $effective > $date;
}

function studentStatusHistory(mysqli $conn, string $studentId): array
{
    $stmt = $conn->prepare('SELECT * FROM student_status_history WHERE TRIM(STUDENT_ID)=TRIM(?) ORDER BY EFFECTIVE_DATE DESC, ID DESC');
    $stmt->bind_param('s', $studentId);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

/** Caller owns transaction and has already re-authenticated the administrator. */
function applyStudentExitStatus(mysqli $conn, array $student, string $status, string $reasonCategory, string $explanation, string $effectiveDate, string $administrator, string $schoolYear): void
{
    if (!in_array($status, studentExitStatuses(), true)) throw new RuntimeException('Choose Dropped, Transferred, or Expelled.');
    if ($reasonCategory === '' || mb_strlen($reasonCategory) > 80 || $explanation === '' || mb_strlen($explanation) > 1000) throw new RuntimeException('A reason category and explanation are required.');
    if (!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $effectiveDate) || $effectiveDate > date('Y-m-d')) throw new RuntimeException('The effective date must be today or earlier.');
    if (($student['ENROLLMENT_STATUS'] ?? 'Enrolled') !== 'Enrolled') throw new RuntimeException('Only an enrolled student can receive an exit status.');
    $previous = (string) ($student['ENROLLMENT_STATUS'] ?? 'Enrolled');
    $archiveReason = $status . ': ' . $reasonCategory;
    $update = $conn->prepare("UPDATE students SET ENROLLMENT_STATUS=?, STUDENT_STATUS='Archived', IS_ARCHIVED=1, ARCHIVE_REASON=?, ARCHIVED_AT=NOW(), ARCHIVED_BY=? WHERE ID=? AND ENROLLMENT_STATUS='Enrolled'");
    $recordId = (int) $student['ID'];
    $update->bind_param('sssi', $status, $archiveReason, $administrator, $recordId);
    $update->execute();
    if ($update->affected_rows !== 1) throw new RuntimeException('The student status changed before approval. Refresh and review the record.');
    $insert = $conn->prepare('INSERT INTO student_status_history (STUDENT_RECORD_ID,STUDENT_ID,SCHOOL_YEAR,PREVIOUS_STATUS,NEW_STATUS,LEGACY_SOURCE_STATUS,REASON_CATEGORY,EXPLANATION,EFFECTIVE_DATE,INITIATED_BY,APPROVED_BY) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
    $legacy = '';
    $studentId = (string) $student['STUDENT_ID'];
    $insert->bind_param('issssssssss', $recordId, $studentId, $schoolYear, $previous, $status, $legacy, $reasonCategory, $explanation, $effectiveDate, $administrator, $administrator);
    $insert->execute();
}
