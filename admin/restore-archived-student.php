<?php
require "page-guard.php";
require "../config/db_conn.php";
require "../includes/csrf-token.php";
require "../includes/student-profile-schema.php";
require "../includes/student-promotion-schema.php";
require "../includes/student-status-schema.php";
require "../includes/school-year-schema.php";

ensureStudentProfileColumns($conn);
ensureStudentPromotionSchema($conn);
ensureSchoolYearRolloverSchema($conn);
ensureStudentStatusManagementSchema($conn);

if (!hash_equals($_SESSION["csrf_token"] ?? "", $_POST["csrf_token"] ?? "")) {
    http_response_code(400);
    exit("Invalid request.");
}

$id = (int) ($_POST["id"] ?? 0);
$student = $conn->prepare("SELECT ID,STUDENT_ID,GRADE,STRAND,SECTION,ENROLLMENT_STATUS FROM students WHERE ID=? LIMIT 1");
$student->bind_param('i', $id);
$student->execute();
$placement = $student->get_result()->fetch_assoc();
if (!$placement) {
    $_SESSION['toast'] = ['message' => 'Student record was not found.', 'type' => 'error'];
    header('Location: archived-students.php');
    exit;
}
if (!in_array(($placement['ENROLLMENT_STATUS'] ?? ''), ['Archived', 'Dropped', 'Transferred'], true)) {
    $_SESSION['toast'] = ['message' => 'Only manually archived, dropped, or transferred student profiles can be restored. Expelled and graduated records remain preserved as historical records.', 'type' => 'error'];
    header('Location: archived-students.php');
    exit;
}
if (!studentSectionHasCapacity($conn, (int) $placement['GRADE'], (string) $placement['STRAND'], (string) $placement['SECTION'])) {
    $_SESSION['toast'] = ['message' => studentSectionCapacityMessage((int) $placement['GRADE'], (string) $placement['SECTION']), 'type' => 'error'];
    header('Location: archived-students.php');
    exit;
}
try {
    $conn->begin_transaction();
    $priorStatus = (string) $placement['ENROLLMENT_STATUS'];
    $restore = $conn->prepare("UPDATE students SET ENROLLMENT_STATUS='Enrolled', STUDENT_STATUS='Active', IS_ARCHIVED=0, ARCHIVE_REASON='', ARCHIVED_AT=NULL WHERE ID=? AND ENROLLMENT_STATUS=?");
    $restore->bind_param("is", $id, $priorStatus);
    $restore->execute();
    if ($restore->affected_rows !== 1) throw new RuntimeException('The student record changed before it could be restored.');
    if (in_array($priorStatus, ['Dropped', 'Transferred'], true)) {
        $setting = $conn->query('SELECT ACTIVE_SCHOOL_YEAR FROM school_year_settings WHERE ID=1')->fetch_assoc();
        $year = (string) ($setting['ACTIVE_SCHOOL_YEAR'] ?? '');
        $admin = substr(trim((string) ($_SESSION['admin-user'] ?? 'Administrator')), 0, 100) ?: 'Administrator';
        $category = 'Return to enrollment';
        $note = $priorStatus === 'Transferred'
            ? 'Transferred learner restored to active enrollment by administrator.'
            : 'Dropped learner restored to active enrollment by administrator.';
        $effective = date('Y-m-d'); $legacy = '';
        $history = $conn->prepare('INSERT INTO student_status_history (STUDENT_RECORD_ID,STUDENT_ID,SCHOOL_YEAR,PREVIOUS_STATUS,NEW_STATUS,LEGACY_SOURCE_STATUS,REASON_CATEGORY,EXPLANATION,EFFECTIVE_DATE,INITIATED_BY,APPROVED_BY) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
        $recordId = (int) $placement['ID']; $studentId = (string) $placement['STUDENT_ID']; $enrolled = 'Enrolled';
        $history->bind_param('issssssssss', $recordId, $studentId, $year, $priorStatus, $enrolled, $legacy, $category, $note, $effective, $admin, $admin);
        $history->execute();
    }
    $conn->commit();
} catch (Throwable $error) {
    $conn->rollback();
    $_SESSION['toast'] = ['message' => $error instanceof RuntimeException ? $error->getMessage() : 'The student could not be restored.', 'type' => 'error'];
    header("Location: archived-students.php"); exit;
}

$_SESSION["toast"] = [
    "message" => $restore->affected_rows
        ? "Student restored to Enrolled status."
        : "Archived student was not found.",
    "type" => $restore->affected_rows ? "success" : "error",
];
header("Location: student-list.php?view=archived");
exit;
