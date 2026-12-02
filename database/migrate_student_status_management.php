<?php
/** CLI-only, idempotent additive migration. */
require_once __DIR__ . '/../config/db_conn.php';
require_once __DIR__ . '/../includes/student-profile-schema.php';
require_once __DIR__ . '/../includes/student-promotion-schema.php';
require_once __DIR__ . '/../includes/student-status-schema.php';
if (PHP_SAPI !== 'cli') exit("Run from the command line.\n");
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn->begin_transaction();
try {
    ensureStudentProfileColumns($conn);
    ensureStudentPromotionSchema($conn);
    ensureStudentStatusManagementSchema($conn);
    $legacy = $conn->prepare("SELECT ID,STUDENT_ID,COALESCE(ARCHIVE_REASON,'') reason FROM students WHERE ENROLLMENT_STATUS='Kickout'");
    $legacy->execute();
    $rows = $legacy->get_result()->fetch_all(MYSQLI_ASSOC);
    $update = $conn->prepare("UPDATE students SET ENROLLMENT_STATUS='Expelled' WHERE ID=? AND ENROLLMENT_STATUS='Kickout'");
    $exists = $conn->prepare("SELECT 1 FROM student_status_history WHERE STUDENT_RECORD_ID=? AND LEGACY_SOURCE_STATUS='Kickout' LIMIT 1");
    $insert = $conn->prepare("INSERT INTO student_status_history (STUDENT_RECORD_ID,STUDENT_ID,PREVIOUS_STATUS,NEW_STATUS,LEGACY_SOURCE_STATUS,REASON_CATEGORY,EXPLANATION,EFFECTIVE_DATE,INITIATED_BY,APPROVED_BY) VALUES (?,?,'Enrolled','Expelled','Kickout','Legacy conversion',?,CURDATE(),'System migration','System migration')");
    foreach ($rows as $row) {
        $id = (int) $row['ID']; $exists->bind_param('i', $id); $exists->execute();
        if (!$exists->get_result()->fetch_assoc()) { $note = trim((string)$row['reason']) ?: 'Legacy Kickout record; original detail unavailable.'; $insert->bind_param('iss', $id, $row['STUDENT_ID'], $note); $insert->execute(); }
        $update->bind_param('i', $id); $update->execute();
    }
    $conn->commit();
    echo "Student status management migration complete.\n";
} catch (Throwable $error) { $conn->rollback(); fwrite(STDERR, $error->getMessage()."\n"); exit(1); }
