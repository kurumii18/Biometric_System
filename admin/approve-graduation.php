<?php
require 'page-guard.php';
require_once '../config/db_conn.php';
require_once '../includes/csrf-token.php';
require_once '../includes/student-promotion-schema.php';
require_once '../includes/student-status-schema.php';
require_once '../includes/school-year-schema.php';
require_once '../includes/graduation-eligibility.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
ensureStudentPromotionSchema($conn); ensureStudentStatusManagementSchema($conn); ensureSchoolYearRolloverSchema($conn);
function graduationRedirect(int $id,string $message,string $type='error'): void { $_SESSION['toast']=['message'=>$message,'type'=>$type]; header('Location: edit-student.php?id='.$id.'&tab=academic'); exit; }
$id=(int)($_POST['id'] ?? 0);
if ($_SERVER['REQUEST_METHOD']!=='POST' || !hash_equals($_SESSION['csrf_token'] ?? '', (string)($_POST['csrf_token'] ?? ''))) graduationRedirect($id,'The graduation approval request expired.');
$admin=$conn->prepare('SELECT ADMIN_PASS FROM admins WHERE ADMIN_ID=?');$adminId=(int)($_SESSION['user-id']??0);$admin->bind_param('i',$adminId);$admin->execute();$account=$admin->get_result()->fetch_assoc();
if(!$account || !password_verify((string)($_POST['current_password']??''),$account['ADMIN_PASS'])) graduationRedirect($id,'Administrator password is incorrect.');
try {
    $student=$conn->prepare("SELECT STUDENT_ID,GRADE,ENROLLMENT_STATUS FROM students WHERE ID=? AND GRADE=12 AND ENROLLMENT_STATUS='Enrolled' LIMIT 1");$student->bind_param('i',$id);$student->execute();$row=$student->get_result()->fetch_assoc();
    if(!$row) throw new RuntimeException('Only enrolled Grade 12 students can receive graduation approval.');
    $eligibility=studentGraduationEligibility($conn,(string)$row['STUDENT_ID']); if(!$eligibility['eligible']) throw new RuntimeException('Graduation cannot be approved: '.implode(' ', $eligibility['blockers']));
    $setting=$conn->query('SELECT ACTIVE_SCHOOL_YEAR FROM school_year_settings WHERE ID=1')->fetch_assoc();$year=(string)($setting['ACTIVE_SCHOOL_YEAR']??'');
    $approval=$conn->prepare("INSERT INTO student_graduation_approvals (STUDENT_ID,SCHOOL_YEAR,ELIGIBILITY_FINGERPRINT,STATUS,APPROVED_BY,APPROVED_AT,REVOKED_BY,REVOKED_AT,REVOCATION_REASON) VALUES (?,?,'','Approved',?,NOW(),NULL,NULL,'') ON DUPLICATE KEY UPDATE ELIGIBILITY_FINGERPRINT=VALUES(ELIGIBILITY_FINGERPRINT),STATUS='Approved',APPROVED_BY=VALUES(APPROVED_BY),APPROVED_AT=NOW(),REVOKED_BY=NULL,REVOKED_AT=NULL,REVOCATION_REASON=''");
    $user=(string)($_SESSION['admin-user']??'Administrator');$fingerprint=(string)$eligibility['fingerprint'];$approval->bind_param('sss',$row['STUDENT_ID'],$year,$fingerprint);$approval->execute();
    graduationRedirect($id,'Graduation eligibility approved. Rollover will re-check this approval before graduation.','success');
} catch(Throwable $error) { graduationRedirect($id,$error instanceof RuntimeException?$error->getMessage():'Graduation approval could not be saved.'); }
