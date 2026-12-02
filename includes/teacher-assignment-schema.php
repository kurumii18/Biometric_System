<?php
require_once __DIR__ . "/teacher-profile-schema.php";
require_once __DIR__ . "/teacher-access-schema.php";

/**
 * Legacy subject assignments are retained for audit history only.  Live
 * teacher access is based exclusively on the teacher's advisory section.
 */
function ensureTeacherAssignmentSchema(mysqli $conn): void
{
    ensureTeacherProfileColumns($conn);
    ensureTeacherAccessSchema($conn);
}

function teacherAssignments(mysqli $conn, int $teacherId): array
{
    $stmt = $conn->prepare(
        "SELECT GRADE,STRAND,SECTION,'' AS SUBJECT FROM current_teacher_advisory_assignments WHERE TEACHER_ID=? ORDER BY GRADE,SECTION",
    );
    $stmt->bind_param("i", $teacherId);
    $stmt->execute();
    $result = $stmt->get_result();
    $assignments = [];
    while ($row = $result->fetch_assoc()) {
        $assignments[] = $row;
    }
    return $assignments;
}
