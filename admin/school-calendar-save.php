<?php
require "page-guard.php";
require "../config/db_conn.php";
require "../includes/school-calendar-schema.php";
ensureSchoolCalendarSchema($conn);

if (!hash_equals($_SESSION["csrf_token"] ?? "", $_POST["csrf_token"] ?? "")) {
    $_SESSION["toast"] = ["message" => "The request expired. Please try again.", "type" => "error"];
    header("Location: school-year-rollover.php?view=schedule");
    exit();
}

$action = (string) ($_POST["action"] ?? "save");
$date = trim((string) ($_POST["calendar_date"] ?? ""));

if ($action === "save_break") {
    $startDate = trim((string) ($_POST["start_date"] ?? ""));
    $endDate = trim((string) ($_POST["end_date"] ?? ""));
    $label = trim((string) ($_POST["label"] ?? ""));
    if (setSchoolVacationRange($conn, $startDate, $endDate, $label)) {
        $_SESSION["toast"] = ["message" => "School break saved from " . $startDate . " through " . $endDate . ". Student attendance is disabled for these dates.", "type" => "success"];
    } else {
        $_SESSION["toast"] = ["message" => "Choose a valid school-break range of up to 371 days.", "type" => "error"];
    }
    header("Location: school-year-rollover.php?view=schedule");
    exit();
}

if ($action === 'save_grade_schedule') {
    $scheduleDate = trim((string) ($_POST['calendar_date'] ?? ''));
    $label = trim((string) ($_POST['label'] ?? ''));
    $classType = (string) ($_POST['class_type'] ?? 'remedial');
    $grades = normaliseSchoolCalendarGrades($_POST['grades'] ?? []);
    $isSaturday = preg_match('/^\d{4}-\d{2}-\d{2}$/', $scheduleDate)
        && (int) date('N', strtotime($scheduleDate)) === 6;

    if (!$isSaturday) {
        $_SESSION['toast'] = ['message' => 'Saturday/remedial classes must be scheduled on a Saturday. Use the regular calendar form for another special school day.', 'type' => 'error'];
    } elseif (!$grades) {
        $_SESSION['toast'] = ['message' => 'Choose at least one eligible grade level.', 'type' => 'error'];
    } else {
        $prefix = $classType === 'saturday_class' ? 'Saturday class' : 'Remedial class';
        $label = $label !== '' ? $label : $prefix;
        if (setSchoolCalendarEntry($conn, $scheduleDate, 'special', $label, $grades)) {
            $_SESSION['toast'] = ['message' => $prefix . ' saved for ' . $scheduleDate . ' (' . schoolCalendarGradeScopeLabel(['GRADE_SCOPE' => implode(',', $grades)]) . '). Attendance is now enabled only for those learners.', 'type' => 'success'];
        } else {
            $_SESSION['toast'] = ['message' => 'Could not save the grade-specific Saturday schedule.', 'type' => 'error'];
        }
    }
    header('Location: school-year-rollover.php?view=schedule');
    exit();
}

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    $_SESSION["toast"] = ["message" => "Choose a valid date.", "type" => "error"];
    header("Location: school-year-rollover.php?view=schedule");
    exit();
}

if ($action === "delete") {
    deleteSchoolCalendarEntry($conn, $date);
    $_SESSION["toast"] = ["message" => "Calendar entry removed. The date now follows the default weekday rule.", "type" => "success"];
} else {
    $type = (string) ($_POST["day_type"] ?? "school");
    $label = trim((string) ($_POST["label"] ?? ""));
    if (setSchoolCalendarEntry($conn, $date, $type, $label)) {
        $_SESSION["toast"] = ["message" => "Calendar updated for " . $date . ".", "type" => "success"];
    } else {
        $_SESSION["toast"] = ["message" => "Choose a valid day type.", "type" => "error"];
    }
}

header("Location: school-year-rollover.php?view=schedule");
exit();
