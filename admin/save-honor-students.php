<?php
require 'page-guard.php';
require_once '../config/db_conn.php';
require_once '../includes/student-honor-schema.php';
require_once '../includes/csrf-token.php';

ensureStudentHonorSchema($conn);

$redirect = 'student-list.php?view=active';
if ($_SERVER['REQUEST_METHOD'] !== 'POST'
    || empty($_SESSION['csrf_token'])
    || !hash_equals($_SESSION['csrf_token'], (string) ($_POST['csrf_token'] ?? ''))) {
    $_SESSION['toast'] = ['message' => 'The honor student selection expired. Refresh and try again.', 'type' => 'error'];
    header('Location: ' . $redirect);
    exit;
}

$expectedYear = trim((string) ($_POST['expected_school_year'] ?? ''));
$postedIds = $_POST['student_ids'] ?? [];
if ($expectedYear === '' || !is_array($postedIds) || count($postedIds) > 5000) {
    $_SESSION['toast'] = ['message' => 'Choose a valid honor student selection.', 'type' => 'error'];
    header('Location: ' . $redirect);
    exit;
}

$selectedIds = [];
foreach ($postedIds as $value) {
    if (!is_string($value) && !is_numeric($value)) {
        $_SESSION['toast'] = ['message' => 'A student in the selection is invalid.', 'type' => 'error'];
        header('Location: ' . $redirect);
        exit;
    }
    $studentId = trim((string) $value);
    if ($studentId === '' || strlen($studentId) > 50) {
        $_SESSION['toast'] = ['message' => 'A student in the selection is invalid.', 'type' => 'error'];
        header('Location: ' . $redirect);
        exit;
    }
    $selectedIds[$studentId] = true;
}

$adminName = substr(trim((string) ($_SESSION['admin-user'] ?? 'Administrator')), 0, 100) ?: 'Administrator';
try {
    $conn->begin_transaction();
    $setting = $conn->query('SELECT ACTIVE_SCHOOL_YEAR FROM school_year_settings WHERE ID=1 FOR UPDATE')->fetch_assoc();
    $schoolYear = (string) ($setting['ACTIVE_SCHOOL_YEAR'] ?? '');
    if ($schoolYear === '' || $schoolYear !== $expectedYear) {
        throw new RuntimeException('The active school year changed. Refresh the student list and try again.');
    }

    $activeResult = $conn->query("SELECT STUDENT_ID FROM students
        WHERE COALESCE(NULLIF(ENROLLMENT_STATUS,''),'Enrolled')='Enrolled'
          AND COALESCE(IS_ARCHIVED,0)=0 AND COALESCE(STUDENT_STATUS,'Active')<>'Archived'
        FOR UPDATE");
    $activeIds = [];
    foreach ($activeResult as $row) $activeIds[trim((string) $row['STUDENT_ID'])] = true;
    foreach ($selectedIds as $studentId => $_) {
        if (!isset($activeIds[$studentId])) {
            throw new RuntimeException('A selected student is no longer on the active roster. Refresh and try again.');
        }
    }

    $existingStmt = $conn->prepare('SELECT STUDENT_ID FROM student_honor_designations WHERE SCHOOL_YEAR=? FOR UPDATE');
    $existingStmt->bind_param('s', $schoolYear);
    $existingStmt->execute();
    $existingIds = [];
    foreach ($existingStmt->get_result() as $row) $existingIds[trim((string) $row['STUDENT_ID'])] = true;

    $activeExistingIds = array_intersect_key($existingIds, $activeIds);
    $add = array_diff_key($selectedIds, $existingIds);
    $remove = array_diff_key($activeExistingIds, $selectedIds);
    $insert = $conn->prepare('INSERT INTO student_honor_designations (STUDENT_ID,SCHOOL_YEAR,DESIGNATED_BY) VALUES (?,?,?)');
    $history = $conn->prepare('INSERT INTO student_honor_designation_history (STUDENT_ID,SCHOOL_YEAR,ACTION,CHANGED_BY) VALUES (?,?,?,?)');
    $delete = $conn->prepare('DELETE FROM student_honor_designations WHERE STUDENT_ID=? AND SCHOOL_YEAR=?');

    foreach ($add as $studentId => $_) {
        $action = 'Marked';
        $insert->bind_param('sss', $studentId, $schoolYear, $adminName);
        $insert->execute();
        $history->bind_param('ssss', $studentId, $schoolYear, $action, $adminName);
        $history->execute();
    }
    foreach ($remove as $studentId => $_) {
        $action = 'Unmarked';
        $history->bind_param('ssss', $studentId, $schoolYear, $action, $adminName);
        $history->execute();
        $delete->bind_param('ss', $studentId, $schoolYear);
        $delete->execute();
    }

    $conn->commit();
    $_SESSION['toast'] = ['message' => count($selectedIds) . ' honor student' . (count($selectedIds) === 1 ? '' : 's') . ' saved for ' . $schoolYear . '.', 'type' => 'success'];
} catch (Throwable $error) {
    $conn->rollback();
    $_SESSION['toast'] = ['message' => $error instanceof RuntimeException ? $error->getMessage() : 'Honor student selection could not be saved. No changes were made.', 'type' => 'error'];
}

header('Location: ' . $redirect);
exit;
