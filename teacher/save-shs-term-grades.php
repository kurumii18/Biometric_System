<?php
require 'page-guard.php';
header('Content-Type: application/json; charset=utf-8');
http_response_code(410);
echo json_encode(['message' => 'Teacher grade entry is no longer used. Submit a retention request from Students when needed.']);
exit;
require_once '../config/db_conn.php';
require_once '../includes/teacher-assignment-schema.php';
require_once '../includes/school-year-schema.php';
require_once '../includes/student-promotion-schema.php';
require_once '../includes/shs-term-schema.php';
require_once '../includes/csrf-token.php';

ensureTeacherAssignmentSchema($conn);
ensureSchoolYearRolloverSchema($conn);
ensureStudentPromotionSchema($conn);
header('Content-Type: application/json; charset=utf-8');

function shsGradeResponse(array $body, int $status = 200): void { http_response_code($status); echo json_encode($body); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') shsGradeResponse(['message'=>'POST is required.'], 405);
if (!hash_equals($_SESSION['csrf_token'] ?? '', (string) ($_POST['csrf_token'] ?? ''))) shsGradeResponse(['message'=>'The grade-entry request expired. Refresh and try again.'], 419);

$teacherId = (int) ($_SESSION['teacher-id'] ?? 0);
$studentRecordId = (int) ($_POST['student_id'] ?? 0);
$term = (int) ($_POST['term'] ?? 0);
$postedGrades = $_POST['grades'] ?? null;
if ($studentRecordId < 1 || $term < 1 || $term > 3 || !is_array($postedGrades)) shsGradeResponse(['message'=>'Choose a valid learner, term, and grade values.'], 422);

$studentStmt = $conn->prepare("SELECT ID,STUDENT_ID,GRADE,STRAND,SECTION FROM students WHERE ID=? AND GRADE IN (11,12) AND ENROLLMENT_STATUS='Enrolled' AND COALESCE(IS_ARCHIVED,0)=0 LIMIT 1");
$studentStmt->bind_param('i', $studentRecordId); $studentStmt->execute();
$student = $studentStmt->get_result()->fetch_assoc();
if (!$student) shsGradeResponse(['message'=>'This learner is not available for Senior High grading.'], 404);

$assigned = false;
foreach (teacherAssignments($conn, $teacherId) as $assignment) {
    if ((int)$assignment['GRADE'] === (int)$student['GRADE'] && (string)$assignment['STRAND'] === (string)$student['STRAND'] && (string)$assignment['SECTION'] === (string)$student['SECTION']) { $assigned = true; break; }
}
if (!$assigned) shsGradeResponse(['message'=>'You may only enter grades for your assigned advisory section.'], 403);

$setting = $conn->query('SELECT ACTIVE_SCHOOL_YEAR FROM school_year_settings WHERE ID=1')->fetch_assoc();
$schoolYear = (string) ($setting['ACTIVE_SCHOOL_YEAR'] ?? '');
if ($schoolYear === '') shsGradeResponse(['message'=>'Set the active school year before entering grades.'], 422);
$subjects = shsTermSubjectsForClass($conn, $schoolYear, (int)$student['GRADE'], (string)$student['STRAND'], (string)$student['SECTION'], $term);
if (!$subjects) shsGradeResponse(['message'=>'No trimester curriculum is configured for this class.'], 422);

$entered = [];
foreach ($subjects as $subjectRow) {
    $subject = (string) $subjectRow['SUBJECT'];
    $raw = $postedGrades[$subject] ?? null;
    if ($raw === null || trim((string)$raw) === '') { $entered[$subject] = null; continue; }
    if (!is_numeric($raw) || (float)$raw < 0 || (float)$raw > 100) shsGradeResponse(['message'=>'Each grade must be a number from 0 to 100.'], 422);
    $entered[$subject] = round((float)$raw, 2);
}

$save = $conn->prepare('INSERT INTO student_shs_term_results (STUDENT_ID,SCHOOL_YEAR,GRADE,STRAND,SECTION,TERM,SUBJECT,TERM_GRADE,RESULT,TEACHER_ID) VALUES (?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE GRADE=VALUES(GRADE),STRAND=VALUES(STRAND),SECTION=VALUES(SECTION),TERM_GRADE=VALUES(TERM_GRADE),RESULT=VALUES(RESULT),TEACHER_ID=VALUES(TEACHER_ID)');
$remove = $conn->prepare('DELETE FROM student_shs_term_results WHERE STUDENT_ID=? AND SCHOOL_YEAR=? AND TERM=? AND SUBJECT=?');
try {
    $conn->begin_transaction();
    foreach ($entered as $subject => $grade) {
        if ($grade === null) { $studentNumber=(string)$student['STUDENT_ID']; $remove->bind_param('ssis', $studentNumber,$schoolYear,$term,$subject); $remove->execute(); continue; }
        $result = studentResultRemark($grade); $studentNumber=(string)$student['STUDENT_ID']; $studentGrade=(int)$student['GRADE']; $strand=(string)$student['STRAND']; $section=(string)$student['SECTION'];
        $save->bind_param('ssissisdsi', $studentNumber,$schoolYear,$studentGrade,$strand,$section,$term,$subject,$grade,$result,$teacherId);
        $save->execute();
    }
    $conn->commit();
} catch (Throwable $error) {
    $conn->rollback();
    shsGradeResponse(['message'=>'Could not save the trimester grades. No changes were made.'], 500);
}
$_SESSION['toast'] = ['message'=>'Term '.$term.' grades saved successfully.', 'type'=>'success'];
shsGradeResponse(['message'=>'Term '.$term.' grades saved.']);
