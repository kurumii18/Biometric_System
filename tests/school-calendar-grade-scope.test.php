<?php
require_once __DIR__ . '/../includes/school-calendar-schema.php';

$tests = 0;
function calendarScopeExpect(bool $condition, string $message): void {
    global $tests;
    $tests++;
    if (!$condition) throw new RuntimeException($message);
}

calendarScopeExpect(normaliseSchoolCalendarGrades(['8', 7, 8, 6, 13]) === [7, 8], 'Only Grade 7–12 values are accepted.');
calendarScopeExpect(schoolCalendarEntryGrades(['GRADE_SCOPE' => '*']) === SCHOOL_CALENDAR_GRADES, 'Legacy entries remain all-grade.');
calendarScopeExpect(schoolCalendarEntryAllowsGrade(['GRADE_SCOPE' => '7,9,12'], 9), 'Selected grade is accepted.');
calendarScopeExpect(!schoolCalendarEntryAllowsGrade(['GRADE_SCOPE' => '7,9,12'], 8), 'Unselected grade is blocked.');
calendarScopeExpect(schoolCalendarGradeScopeLabel(['GRADE_SCOPE' => '7,9']) === 'Grades 7, 9', 'Scope label is readable.');
echo "$tests school calendar grade-scope tests passed.\n";
