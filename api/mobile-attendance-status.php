<?php
/**
 * Returns today's attendance availability for an authenticated mobile scanner.
 *
 * This lets the app explain a weekend, holiday, suspension, or school break
 * before it turns on the camera. The scan endpoint still enforces the same
 * rule, so this endpoint is only a clearer user-facing preflight check.
 */
require __DIR__ . '/mobile-session-config.php';
startMobileApiSession();
header('Content-Type: application/json');

if (empty($_SESSION['is-authenticated']) || ($_SESSION['user-role'] ?? '') !== 'mobile_scanner') {
    http_response_code(401);
    echo json_encode(['ok' => false, 'message' => 'Mobile scanner session expired. Sign in again.']);
    exit;
}

require __DIR__ . '/../config/db_conn.php';
require __DIR__ . '/../includes/mobile-scanner-settings.php';
require __DIR__ . '/../includes/school-calendar-schema.php';

$scannerId = (string) ($_SESSION['scanner_id'] ?? '');
if ($scannerId === '' || !mobileScannerIsAuthorized($conn, (string) ($_SESSION['scanner_name'] ?? ''), $scannerId)) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'message' => 'This scanner is no longer authorized. Sign in again.']);
    exit;
}

ensureSchoolCalendarSchema($conn);
$day = schoolDayInfo($conn, date('Y-m-d'));
$typeLabel = schoolCalendarTypeLabel((string) $day['type']);
$reason = trim((string) $day['label']) ?: $typeLabel;
$scheduledGrades = schoolCalendarScheduledGrades($conn, (string) $day['date']);
$gradeScope = $scheduledGrades === null ? '' : 'Grades ' . implode(', ', $scheduledGrades);
$availableMessage = $scheduledGrades === null
    ? 'Attendance is available today.'
    : 'Attendance is available today only for ' . $gradeScope . '.';

echo json_encode([
    'ok' => true,
    'date' => $day['date'],
    'is_school_day' => (bool) $day['is_school_day'],
    'day_type' => $day['type'],
    'day_label' => $reason,
    'eligible_grades' => $scheduledGrades,
    'is_grade_scoped' => $scheduledGrades !== null,
    'message' => $day['is_school_day']
        ? $availableMessage
        : 'Attendance is unavailable today: ' . $reason . '.',
]);
