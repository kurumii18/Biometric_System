<?php
require_once __DIR__ . '/attendance-schema.php';
require_once __DIR__ . '/school-calendar-schema.php';

/**
 * Create one system absence for every active learner who has not timed in by
 * the applicable fixed cutoff. The operation is idempotent and intentionally
 * does not depend on the optional whole-day attendance workflow.
 */
function finalizeAutomaticAbsences(mysqli $conn, ?DateTimeImmutable $now = null): array
{
    ensureAttendanceTimeOutColumn($conn);
    ensureSchoolCalendarSchema($conn);
    $now ??= new DateTimeImmutable('now');
    $date = $now->format('Y-m-d');
    $clock = $now->format('H:i:s');

    if (!isSchoolDay($conn, $date)) {
        return ['created' => 0, 'date' => $date, 'reason' => 'non_school_day'];
    }

    $jhsDue = $clock >= ATTENDANCE_JHS_ABSENCE_FINALIZE_AT;
    $shsDue = $clock >= ATTENDANCE_SHS_ABSENCE_FINALIZE_AT;
    if (!$jhsDue && !$shsDue) {
        return ['created' => 0, 'date' => $date, 'reason' => 'before_cutoff'];
    }

    $gradePredicate = $jhsDue && $shsDue
        ? 's.GRADE BETWEEN 7 AND 12'
        : ($shsDue ? 's.GRADE BETWEEN 11 AND 12' : 's.GRADE BETWEEN 7 AND 10');
    // A Saturday/remedial schedule can be approved for only selected grades.
    // Restrict the automatic-absence batch to exactly that approved scope.
    $scheduledGrades = schoolCalendarScheduledGrades($conn, $date);
    if ($scheduledGrades !== null) {
        $scope = implode(',', array_map('intval', $scheduledGrades));
        $gradePredicate = '(' . $gradePredicate . ') AND s.GRADE IN (' . $scope . ')';
    }
    $insert = $conn->prepare("INSERT IGNORE INTO attendance
        (STUDENT_ID,STUDENT_NAME,TIME_IN,ATTENDANCE_REMARK,ATTENDANCE_NOTE,IS_AUTO_ABSENT,GRADE_SNAPSHOT,STRAND_SNAPSHOT,SECTION_SNAPSHOT)
        SELECT s.STUDENT_ID,s.STUDENT_NAME,CONCAT(?,' 00:00:00'),'Absent',
            CONCAT('Automatically marked absent after ', CASE WHEN s.GRADE BETWEEN 11 AND 12 THEN '2:30 PM' ELSE '4:30 PM' END, ' cutoff.'),
            1,s.GRADE,s.STRAND,s.SECTION
        FROM students s
        LEFT JOIN attendance a ON TRIM(a.STUDENT_ID)=TRIM(s.STUDENT_ID) AND DATE(a.TIME_IN)=?
        WHERE a.ID IS NULL
          AND COALESCE(s.ENROLLMENT_STATUS,'Enrolled')='Enrolled'
          AND COALESCE(s.IS_ARCHIVED,0)=0
          AND COALESCE(s.STUDENT_STATUS,'Active') NOT IN ('Archived','Pending')
          AND {$gradePredicate}");
    $insert->bind_param('ss', $date, $date);
    $insert->execute();
    return ['created' => $insert->affected_rows, 'date' => $date, 'reason' => 'finalized'];
}
