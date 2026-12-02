<?php
require 'page-guard.php';
require_once '../config/db_conn.php';
require_once '../includes/student-promotion-schema.php';
require_once '../includes/promotion-runner.php';
require_once '../includes/student-status-schema.php';
require_once '../includes/student-honor-schema.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

ensureStudentPromotionSchema($conn);
ensurePromotionPolicySchema($conn);
ensureStudentStatusManagementSchema($conn);
ensureStudentHonorSchema($conn);

function rolloverFail(string $message): void
{
    $_SESSION['toast']=['message'=>$message,'type'=>'error'];
    header('Location: school-year-rollover.php'); exit;
}
if ($_SERVER['REQUEST_METHOD']!=='POST' || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'],(string)($_POST['csrf_token'] ?? ''))) rolloverFail('The rollover request expired.');
if (($_POST['end_school_year_confirmation'] ?? '')!=='1') rolloverFail('Confirm that the school year has ended.');
$admin=$conn->prepare('SELECT ADMIN_PASS FROM admins WHERE ADMIN_USER=?');
$admin->bind_param('s',$_SESSION['admin-user']); $admin->execute(); $account=$admin->get_result()->fetch_assoc();
if (!$account || !password_verify((string)($_POST['current_password'] ?? ''),$account['ADMIN_PASS'])) rolloverFail('Administrator password is incorrect. No student records were changed.');
try {
    $posted=$_POST['plans'] ?? [];
    if (!is_array($posted)) throw new RuntimeException('Choose valid promotion targets.');
    $targets=promotionValidatedTargets($posted);
    $choices=['outcomes'=>$_POST['outcomes'] ?? [],'archive_reasons'=>$_POST['archive_reasons'] ?? [],'strand_choices'=>$_POST['strand_choices'] ?? [],'honor_sections'=>$_POST['honor_sections'] ?? [],'sectioning_seed'=>filter_var($_POST['sectioning_seed'] ?? null,FILTER_VALIDATE_INT)];
    if (!is_array($choices['outcomes']) || !is_array($choices['archive_reasons']) || !is_array($choices['strand_choices']) || !is_array($choices['honor_sections']) || $choices['sectioning_seed'] === false || $choices['sectioning_seed'] === null || $choices['sectioning_seed'] < 1 || $choices['sectioning_seed'] > 2147483646) throw new RuntimeException('Choose valid rollover outcomes, Grade 11 strands, honor sections, and a current sectioning preview.');
    // Match the preview representation: automatic outcomes are omitted rather
    // than being represented by empty string entries.
    $choices['outcomes']=array_filter($choices['outcomes'],static fn($value): bool => $value === 'Retained');
    $result=executePromotionRollover($conn,(string)($_POST['expected_school_year'] ?? ''),$targets,$choices,(string)($_POST['preview_fingerprint'] ?? ''),$_SESSION['admin-user']);
    $s=$result['summary'];
    $pendingStrand = (int) ($s['pending_strand'] ?? 0);
    $pendingMessage = $pendingStrand ? ", {$pendingStrand} pending Grade 11 strand placement" : '';
    $_SESSION['toast']=['message'=>"Next school year confirmed: {$s['promoted']} promoted ({$s['honor']} honor; {$s['regular']} regular){$pendingMessage}, {$s['retained']} retained, {$s['remedial']} remedial, and {$s['graduated']} authorized graduates. Active school year: {$result['next_year']}.",'type'=>'success'];
} catch (mysqli_sql_exception $error) {
    error_log('Rollover database failure: '.$error->getMessage());
    rolloverFail('Rollover failed. The transaction was rolled back; student placements and school-year history were not changed.');
} catch (RuntimeException $error) { rolloverFail($error->getMessage()); }
catch (Throwable $error) {
    error_log('Rollover failed: '.$error->getMessage());
    rolloverFail('Rollover failed. The transaction was rolled back; student placements and school-year history were not changed.');
}
header('Location: school-year-rollover.php'); exit;
