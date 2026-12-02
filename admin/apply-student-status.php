<?php
require 'page-guard.php';
require_once '../config/db_conn.php';
require_once '../includes/csrf-token.php';
require_once '../includes/student-profile-schema.php';
require_once '../includes/student-promotion-schema.php';
require_once '../includes/student-status-schema.php';
require_once '../includes/school-year-schema.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
ensureStudentProfileColumns($conn); ensureStudentPromotionSchema($conn); ensureSchoolYearRolloverSchema($conn); ensureStudentStatusManagementSchema($conn);
function statusRedirect(int $id, string $message, string $type='error'): void { $_SESSION['toast']=['message'=>$message,'type'=>$type]; header('Location: edit-student.php?id='.$id.'&tab=profile'); exit; }
$id = (int)($_POST['id'] ?? 0);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals($_SESSION['csrf_token'] ?? '', (string)($_POST['csrf_token'] ?? ''))) statusRedirect($id, 'The status request expired.');
$admin = $conn->prepare('SELECT ADMIN_PASS FROM admins WHERE ADMIN_ID=? LIMIT 1'); $adminId=(int)($_SESSION['user-id'] ?? 0); $admin->bind_param('i',$adminId); $admin->execute(); $account=$admin->get_result()->fetch_assoc();
if (!$account || !password_verify((string)($_POST['current_password'] ?? ''), $account['ADMIN_PASS'])) statusRedirect($id, 'Administrator password is incorrect. No student record was changed.');
try {
    $conn->begin_transaction();
    $student = $conn->prepare('SELECT * FROM students WHERE ID=? FOR UPDATE'); $student->bind_param('i',$id); $student->execute(); $row=$student->get_result()->fetch_assoc();
    if (!$row) throw new RuntimeException('Student profile not found.');
    $setting=$conn->query('SELECT ACTIVE_SCHOOL_YEAR FROM school_year_settings WHERE ID=1')->fetch_assoc();
    applyStudentExitStatus($conn, $row, trim((string)($_POST['status'] ?? '')), trim((string)($_POST['reason_category'] ?? '')), trim((string)($_POST['explanation'] ?? '')), trim((string)($_POST['effective_date'] ?? '')), (string)($_SESSION['admin-user'] ?? 'Administrator'), (string)($setting['ACTIVE_SCHOOL_YEAR'] ?? ''));
    $conn->commit(); statusRedirect($id, 'Student status recorded. Attendance history and academic records were retained.', 'success');
} catch (Throwable $error) { $conn->rollback(); statusRedirect($id, $error instanceof RuntimeException ? $error->getMessage() : 'Status change failed. No record was changed.'); }
