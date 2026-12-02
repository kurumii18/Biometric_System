<?php
require_once __DIR__ . '/../includes/attendance-schema.php';

function expectAbsenceCutoff(string $label, mixed $actual, mixed $expected): void
{
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL {$label}: expected {$expected}, got {$actual}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

expectAbsenceCutoff('Grade 7 uses the Junior High cutoff', attendanceAbsenceCutoffForGrade(7), '16:30:00');
expectAbsenceCutoff('Grade 10 uses the Junior High cutoff', attendanceAbsenceCutoffForGrade(10), '16:30:00');
expectAbsenceCutoff('Grade 11 uses the Senior High cutoff', attendanceAbsenceCutoffForGrade(11), '14:30:00');
expectAbsenceCutoff('Grade 12 uses the Senior High cutoff', attendanceAbsenceCutoffForGrade(12), '14:30:00');
