<?php
session_start();
require "../config/db_conn.php";
require "page-guard.php";
require '../includes/student-profile-schema.php';
require '../includes/student-status-schema.php';
require '../includes/student-placement-options.php';
require '../includes/section-catalog-schema.php';
require '../includes/student-face-references.php';
ensureStudentFaceReferences($conn);
ensureStudentProfileColumns($conn);
ensureStudentStatusManagementSchema($conn);
ensureSectionCatalogColumns($conn);
seedDefaultTeacherSections($conn);

if(!isset($_POST["csrf_token"]) || $_POST["csrf_token"] !== $_SESSION["csrf_token"]){
    die("Invalid CSRF token.");
}

$id = $_POST["id"]; 
$student_id = trim($_POST["student_id"]);
$first_name = trim($_POST['first_name'] ?? '');
$middle_name = trim($_POST['middle_name'] ?? '');
$last_name = trim($_POST['last_name'] ?? '');
$student_name = trim($first_name . ' ' . $middle_name . ' ' . $last_name);
$section = trim($_POST["section"] ?? '');
$grade = (int)($_POST['grade'] ?? 0);
$age = (int)($_POST['age'] ?? 0);
$strand = trim($_POST['strand'] ?? '');
$address = trim($_POST['address'] ?? '');

if (!isValidStudentLrn($student_id)) {
    $_SESSION['toast'] = ['message' => 'LRN must be 12 or 13 digits and contain only numbers.', 'type' => 'error'];
    header("Location: edit-student.php?id=$id");
    exit;
}

$validPlacement = isValidStudentPlacement($grade, $strand, $section) || isApprovedStudentSection($conn, $grade, $strand, $section);
if(!$id || $student_id==='' || $first_name==='' || $last_name==='' || !isValidStudentAge($age) || $address==='' || strlen($address)>255 || !$validPlacement){
    $_SESSION['toast']=['message'=>'All student details are required.','type'=>'error'];
    header("Location: edit-student.php?id=$id");
    exit;
}

// 🛡️ GUARD: Duplicate LRN check
$check_sql = "SELECT ID FROM students WHERE STUDENT_ID = ? AND ID != ?";
$check_stmt = $conn->prepare($check_sql);
$check_stmt->bind_param("si", $student_id, $id);
$check_stmt->execute();

if($check_stmt->get_result()->num_rows > 0) {
    // If ID is taken, send back to edit page with error toast
    $_SESSION["toast"] = ["message" => "Error: LRN $student_id is already registered!", "type" => "error"];
    header("Location: edit-student.php?id=$id");
    exit; 
}

if (!studentSectionHasCapacity($conn, $grade, $strand, $section, (int) $id)) {
    $_SESSION['toast'] = ['message' => studentSectionCapacityMessage($grade, $section), 'type' => 'error'];
    header("Location: edit-student.php?id=$id");
    exit;
}

$prepared = [];
$createdFiles = [];
try {
    $conn->begin_transaction();
    $current = $conn->prepare('SELECT ID,STUDENT_ID,IMAGE_PATH,STUDENT_STATUS FROM students WHERE ID=? FOR UPDATE');
    $current->bind_param('i', $id);
    $current->execute();
    $existing = $current->get_result()->fetch_assoc();
    if (!$existing) throw new RuntimeException('Student profile was not found.');
    if (($existing['STUDENT_STATUS'] ?? 'Active') === 'Pending' && $grade !== 11) {
        throw new RuntimeException('A pending learner must be placed in a Grade 11 strand and section.');
    }
    $db_path = $existing['IMAGE_PATH'];
    $prepared = prepareStudentFaceUploads(false, recognitionReferencePath($db_path), studentFaceReferences($conn, (int)$id));
$stmt = $conn->prepare("UPDATE students SET STUDENT_ID = ?, STUDENT_NAME = ?, FIRST_NAME = ?, MIDDLE_NAME = ?, LAST_NAME = ?, GRADE = ?, AGE = ?, STRAND = ?, ADDRESS = ?, SECTION = ?, IMAGE_PATH = ?, STUDENT_STATUS=CASE WHEN STUDENT_STATUS='Pending' THEN 'Active' ELSE STUDENT_STATUS END WHERE ID = ?");
$stmt->bind_param("sssssiissssi", $student_id, $student_name, $first_name, $middle_name, $last_name, $grade, $age, $strand, $address, $section, $db_path, $id);

    $stmt->execute();
    if (($existing['STUDENT_STATUS'] ?? 'Active') === 'Pending') {
        $setting = $conn->query('SELECT ACTIVE_SCHOOL_YEAR FROM school_year_settings WHERE ID=1')->fetch_assoc();
        $schoolYear = (string) ($setting['ACTIVE_SCHOOL_YEAR'] ?? '');
        $history = $conn->prepare('INSERT INTO student_status_history (STUDENT_RECORD_ID,STUDENT_ID,SCHOOL_YEAR,PREVIOUS_STATUS,NEW_STATUS,LEGACY_SOURCE_STATUS,REASON_CATEGORY,EXPLANATION,EFFECTIVE_DATE,INITIATED_BY,APPROVED_BY) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
        $previousStatus = 'Pending';
        $newStatus = 'Active';
        $legacy = '';
        $category = 'Grade 11 strand placement';
        $explanation = 'Administrator recorded the learner\'s Grade 11 strand and section.';
        $effectiveDate = date('Y-m-d');
        $administrator = (string) ($_SESSION['admin-user'] ?? 'Administrator');
        $recordId = (int) $existing['ID'];
        $history->bind_param('issssssssss', $recordId, $student_id, $schoolYear, $previousStatus, $newStatus, $legacy, $category, $explanation, $effectiveDate, $administrator, $administrator);
        $history->execute();
    }
    saveStudentFaceUploads($conn, (int)$id, $prepared, $createdFiles);
    $conn->commit();
    $_SESSION['toast'] = ['message'=>'Student profile updated successfully!', 'type'=>'success'];
    $redirect = 'student-list.php';
} catch (Throwable $error) {
    $conn->rollback();
    foreach ($createdFiles as $file) @unlink($file);
    error_log('Student update: ' . $error->getMessage());
    $_SESSION['toast'] = ['message'=>$error instanceof RuntimeException && !($error instanceof mysqli_sql_exception) ? $error->getMessage() : 'The student could not be saved. Please try again.', 'type'=>'error'];
    $redirect = 'edit-student.php?id=' . (int)$id;
}
cleanupPreparedStudentFaces($prepared);
if ($prepared && ($_SESSION['toast']['type'] ?? '') === 'success') {
    try { $warmed = warmStudentFaceCache($conn); } catch (Throwable $error) { $warmed = false; }
    if (!$warmed) $_SESSION['toast']['message'] .= ' Photos saved; the recognition cache will refresh on the next scan.';
}
header('Location: ' . $redirect);
exit;
