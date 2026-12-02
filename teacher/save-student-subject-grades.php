<?php
require 'page-guard.php';
header('Content-Type: application/json; charset=utf-8');
http_response_code(410);
echo json_encode(['message' => 'Teacher grade entry is no longer used. Submit a retention request from Students when needed.']);
exit;
require_once '../config/db_conn.php';
require_once '../includes/student-profile-schema.php';
require_once '../includes/teacher-assignment-schema.php';
require_once '../includes/school-year-schema.php';
require '../includes/student-promotion-schema.php';
require '../includes/student-status-schema.php';
require '../includes/csrf-token.php';

ensureStudentProfileColumns($conn);
ensureTeacherAssignmentSchema($conn);
ensureSchoolYearRolloverSchema($conn);
ensureStudentPromotionSchema($conn);
ensureStudentStatusManagementSchema($conn);

header('Content-Type: application/json; charset=utf-8');

function saveGradeSheetResponse(array $body, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($body);
    exit;
}

function enteredGrade($value, bool &$valid): ?float
{
    if ($value === null || trim((string) $value) === '') return null;
    if (!is_numeric($value) || (float) $value < 0 || (float) $value > 100) {
        $valid = false;
        return null;
    }
    return round((float) $value, 2);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') saveGradeSheetResponse(['message' => 'POST is required.'], 405);
if (!hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
    saveGradeSheetResponse(['message' => 'The grade-entry request expired. Refresh and try again.'], 419);
}

$teacherId = (int) ($_SESSION['teacher-id'] ?? 0);
$studentRecordId = (int) ($_POST['student_id'] ?? 0);
$postedGrades = $_POST['grades'] ?? null;
if ($studentRecordId < 1 || !is_array($postedGrades)) {
    saveGradeSheetResponse(['message' => 'Choose a valid student and grade values.'], 422);
}

$subjects = teacherSubjects();
$valid = true;
$entered = [];
foreach ($subjects as $subject) {
    $values = is_array($postedGrades[$subject] ?? null) ? $postedGrades[$subject] : [];
    $entered[$subject] = [
        1 => enteredGrade($values['q1'] ?? null, $valid),
        2 => enteredGrade($values['q2'] ?? null, $valid),
        3 => enteredGrade($values['q3'] ?? null, $valid),
        4 => enteredGrade($values['q4'] ?? null, $valid),
    ];
}
if (!$valid) saveGradeSheetResponse(['message' => 'Each grade must be a number from 0 to 100.'], 422);

$owned = $conn->prepare("SELECT s.ID,s.STUDENT_ID,s.GRADE,s.STRAND,s.SECTION
    FROM students s
    WHERE s.ID=? AND s.ENROLLMENT_STATUS='Enrolled' AND COALESCE(s.IS_ARCHIVED,0)=0
      AND EXISTS (SELECT 1 FROM current_teacher_advisory_assignments ta
            WHERE ta.TEACHER_ID=? AND ta.GRADE=s.GRADE AND ta.SECTION=s.SECTION AND ta.STRAND=s.STRAND)
      LIMIT 1");
$owned->bind_param('ii', $studentRecordId, $teacherId);
$owned->execute();
$student = $owned->get_result()->fetch_assoc();
if (!$student || (int) $student['GRADE'] < 7 || (int) $student['GRADE'] > 10) {
    saveGradeSheetResponse(['message' => 'You may only enter Junior High grades for a student in your assigned class.'], 403);
}

$setting = $conn->query('SELECT ACTIVE_SCHOOL_YEAR FROM school_year_settings WHERE ID=1')->fetch_assoc();
$schoolYear = (string) ($setting['ACTIVE_SCHOOL_YEAR'] ?? '');
if ($schoolYear === '') saveGradeSheetResponse(['message' => 'Set the active school year before entering grades.'], 422);

$studentNumber = (string) $student['STUDENT_ID'];

$save = $conn->prepare('INSERT INTO student_subject_results
    (STUDENT_ID,SCHOOL_YEAR,SUBJECT,RESULT,TEACHER_ID,GRADE,STRAND,SECTION,Q1_GRADE,Q2_GRADE,Q3_GRADE,Q4_GRADE,FINAL_GRADE)
    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)
    ON DUPLICATE KEY UPDATE RESULT=VALUES(RESULT),TEACHER_ID=VALUES(TEACHER_ID),GRADE=VALUES(GRADE),STRAND=VALUES(STRAND),SECTION=VALUES(SECTION),Q1_GRADE=VALUES(Q1_GRADE),Q2_GRADE=VALUES(Q2_GRADE),Q3_GRADE=VALUES(Q3_GRADE),Q4_GRADE=VALUES(Q4_GRADE),FINAL_GRADE=VALUES(FINAL_GRADE)');

try {
    $conn->begin_transaction();
    foreach ($subjects as $subject) {
        $quarters = $entered[$subject];
        $final = studentFinalGrade($quarters);
        $result = studentResultRemark($final);
        $q1 = $quarters[1]; $q2 = $quarters[2]; $q3 = $quarters[3]; $q4 = $quarters[4];
        $studentGrade = (int) $student['GRADE'];
        $strand = (string) $student['STRAND'];
        $section = (string) $student['SECTION'];
        $save->bind_param('ssssiissddddd', $studentNumber, $schoolYear, $subject, $result, $teacherId, $studentGrade, $strand, $section, $q1, $q2, $q3, $q4, $final);
        if (!$save->execute()) throw new RuntimeException('Could not save the subject grades.');
    }
    $retentionReview = syncAutomaticAcademicRetentionRequest($conn, $studentNumber, $schoolYear);
    $conn->commit();
} catch (Throwable $error) {
    $conn->rollback();
    saveGradeSheetResponse(['message' => 'Could not save these grades. No changes were made.'], 500);
}

$message = 'Grades saved for all eight Junior High subjects.';
if (!empty($retentionReview['queued'])) {
    $message .= ' A retention review was sent to the administrator with the quarterly evidence.';
}
$_SESSION['toast'] = ['message' => 'Grades saved successfully.', 'type' => 'success'];
saveGradeSheetResponse(['message' => $message, 'retention_review' => $retentionReview]);
