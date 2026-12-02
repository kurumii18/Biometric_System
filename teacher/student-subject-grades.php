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

ensureStudentProfileColumns($conn);
ensureTeacherAssignmentSchema($conn);
ensureSchoolYearRolloverSchema($conn);
ensureStudentPromotionSchema($conn);

header('Content-Type: application/json; charset=utf-8');

function gradeSheetResponse(array $body, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($body);
    exit;
}

$teacherId = (int) ($_SESSION['teacher-id'] ?? 0);
$studentRecordId = (int) ($_GET['student_id'] ?? 0);
if ($studentRecordId < 1) {
    gradeSheetResponse(['message' => 'Choose a valid student.'], 422);
}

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
    gradeSheetResponse(['message' => 'This Junior High student is not in your assigned class.'], 403);
}

$setting = $conn->query('SELECT ACTIVE_SCHOOL_YEAR FROM school_year_settings WHERE ID=1')->fetch_assoc();
$schoolYear = (string) ($setting['ACTIVE_SCHOOL_YEAR'] ?? '');
if ($schoolYear === '') gradeSheetResponse(['message' => 'Set the active school year before entering grades.'], 422);

$grades = array_fill_keys(teacherSubjects(), ['q1' => null, 'q2' => null, 'q3' => null, 'q4' => null]);
$stored = $conn->prepare('SELECT SUBJECT,Q1_GRADE,Q2_GRADE,Q3_GRADE,Q4_GRADE FROM student_subject_results WHERE STUDENT_ID=? AND SCHOOL_YEAR=?');
$studentNumber = (string) $student['STUDENT_ID'];
$stored->bind_param('ss', $studentNumber, $schoolYear);
$stored->execute();
$result = $stored->get_result();
while ($row = $result->fetch_assoc()) {
    $subject = (string) $row['SUBJECT'];
    if (array_key_exists($subject, $grades)) {
        $grades[$subject] = [
            'q1' => $row['Q1_GRADE'], 'q2' => $row['Q2_GRADE'],
            'q3' => $row['Q3_GRADE'], 'q4' => $row['Q4_GRADE'],
        ];
    }
}

gradeSheetResponse([
    'student_id' => $studentRecordId,
    'subjects' => array_map(fn(string $subject) => ['subject' => $subject] + $grades[$subject], array_keys($grades)),
]);
