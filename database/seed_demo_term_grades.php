<?php
/**
 * Populate missing current-year term grades for local demonstration only.
 * Existing term records are preserved; run with --apply to write changes.
 */
require_once __DIR__ . '/../config/db_conn.php';
require_once __DIR__ . '/../includes/student-promotion-schema.php';
require_once __DIR__ . '/../includes/jhs-term-schema.php';
require_once __DIR__ . '/../includes/shs-term-schema.php';

$apply = in_array('--apply', $argv ?? [], true);
ensureStudentPromotionSchema($conn);
$year = (string) (($conn->query('SELECT ACTIVE_SCHOOL_YEAR FROM school_year_settings WHERE ID=1')->fetch_assoc())['ACTIVE_SCHOOL_YEAR'] ?? '');
if ($year === '') throw new RuntimeException('No active school year is configured.');

$roster = $conn->query("SELECT ID,STUDENT_ID,GRADE,STRAND,SECTION FROM students WHERE ENROLLMENT_STATUS='Enrolled' AND COALESCE(IS_ARCHIVED,0)=0 AND GRADE BETWEEN 7 AND 12 ORDER BY GRADE,STUDENT_ID")->fetch_all(MYSQLI_ASSOC);
$byGrade = [];
foreach ($roster as $student) $byGrade[(int) $student['GRADE']][] = $student;

if (!$apply) {
    echo "Dry run for {$year}: ".count($roster)." active learners. Re-run with --apply to add only missing term grades.\n";
    exit;
}

$jhsInsert = $conn->prepare('INSERT IGNORE INTO student_jhs_term_results (STUDENT_ID,SCHOOL_YEAR,GRADE,STRAND,SECTION,TERM,SUBJECT,TERM_GRADE,RESULT,TEACHER_ID) VALUES (?,?,?,?,?,?,?,?,?,0)');
$shsInsert = $conn->prepare('INSERT IGNORE INTO student_shs_term_results (STUDENT_ID,SCHOOL_YEAR,GRADE,STRAND,SECTION,TERM,SUBJECT,TERM_GRADE,RESULT,TEACHER_ID) VALUES (?,?,?,?,?,?,?,?,?,0)');
$added = ['honor'=>0,'passing'=>0,'failing'=>0,'records'=>0];

$conn->begin_transaction();
try {
    foreach ($byGrade as $grade => $learners) {
        // First learner is the honor example; last learner has three failed
        // subjects. Any middle learners receive passing marks.
        $honorId = (string) $learners[0]['STUDENT_ID'];
        $failingId = (string) $learners[count($learners) - 1]['STUDENT_ID'];
        foreach ($learners as $learnerIndex => $student) {
            $studentId = (string) $student['STUDENT_ID'];
            $category = $studentId === $failingId ? 'failing' : ($studentId === $honorId ? 'honor' : 'passing');
            if ($grade <= 10) {
                ensureJhsTermCurriculumForClass($conn, $year, $grade, (string) $student['STRAND'], (string) $student['SECTION']);
                $subjects = jhsTermSubjectsForClass($conn, $year, $grade, (string) $student['STRAND'], (string) $student['SECTION']);
                $uniqueSubjects = [];
                foreach ($subjects as $row) $uniqueSubjects[mb_strtolower((string) $row['SUBJECT'])] = true;
                $failedSubjects = array_slice(array_keys($uniqueSubjects), 0, 3);
                foreach ($subjects as $row) {
                    $subject = (string) $row['SUBJECT']; $term = (int) $row['TERM'];
                    $isFailed = $category === 'failing' && in_array(mb_strtolower($subject), $failedSubjects, true);
                    $mark = $isFailed ? 70.0 : ($category === 'honor' ? 94.0 : (float) (80 + (($learnerIndex + $term + strlen($subject)) % 8)));
                    $result = studentResultRemark($mark); $strand = (string) $student['STRAND']; $section = (string) $student['SECTION'];
                    $jhsInsert->bind_param('ssissisds', $studentId, $year, $grade, $strand, $section, $term, $subject, $mark, $result);
                    $jhsInsert->execute(); $added['records'] += $jhsInsert->affected_rows;
                }
            } else {
                $stmt = $conn->prepare('SELECT TERM,SUBJECT FROM shs_term_subjects WHERE SCHOOL_YEAR=? AND GRADE=? AND STRAND=? AND SECTION=? ORDER BY TERM,SUBJECT');
                $strand = (string) $student['STRAND']; $section = (string) $student['SECTION']; $stmt->bind_param('siss', $year, $grade, $strand, $section); $stmt->execute();
                $subjects = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                foreach ($subjects as $subjectIndex => $row) {
                    $subject = (string) $row['SUBJECT']; $term = (int) $row['TERM'];
                    $mark = $category === 'failing' && $subjectIndex < 3 ? 70.0 : ($category === 'honor' ? 94.0 : (float) (80 + (($learnerIndex + $term + strlen($subject)) % 8)));
                    $result = studentResultRemark($mark);
                    $shsInsert->bind_param('ssissisds', $studentId, $year, $grade, $strand, $section, $term, $subject, $mark, $result);
                    $shsInsert->execute(); $added['records'] += $shsInsert->affected_rows;
                }
            }
            $added[$category]++;
        }
    }
    $conn->commit();
} catch (Throwable $error) {
    $conn->rollback();
    throw $error;
}
echo "Added {$added['records']} missing term grades for {$year}. Honor: {$added['honor']}; passing: {$added['passing']}; failing: {$added['failing']}.\n";
