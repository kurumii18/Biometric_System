<?php
require_once __DIR__ . '/../includes/student-status-schema.php';
require_once __DIR__ . '/../includes/student-promotion-schema.php';
require_once __DIR__ . '/../includes/promotion-planner.php';
$tests = 0;
function statusExpect($actual, $expected, string $name): void { global $tests; if ($actual !== $expected) throw new RuntimeException($name . ': expected ' . json_encode($expected) . ', got ' . json_encode($actual)); $tests++; echo "PASS {$name}\n"; }
statusExpect(studentExitStatuses(), ['Dropped','Transferred','Expelled'], 'school-approved exit terms');
statusExpect(studentCanAttendOn(['ENROLLMENT_STATUS'=>'Enrolled','IS_ARCHIVED'=>0], date('Y-m-d')), true, 'enrolled learner can attend');
statusExpect(studentCanAttendOn(['ENROLLMENT_STATUS'=>'Dropped','IS_ARCHIVED'=>1], date('Y-m-d')), false, 'dropped learner cannot attend');
statusExpect(studentCanAttendOn(['ENROLLMENT_STATUS'=>'Enrolled','IS_ARCHIVED'=>0,'STATUS_EFFECTIVE_DATE'=>date('Y-m-d')], date('Y-m-d')), false, 'effective date blocks attendance');
$student=['GRADE'=>12,'STRAND'=>'Academic'];
$result=['SUBJECT'=>'Math','GRADE'=>12,'STRAND'=>'Academic','Q1_GRADE'=>90,'Q2_GRADE'=>90,'Q3_GRADE'=>90,'Q4_GRADE'=>90,'FINAL_GRADE'=>90,'RESULT'=>'Passed'];
statusExpect(promotionAcademicStanding($student, [$result], ['Math'])['complete'], true, 'complete Grade 12 subject record');
statusExpect(promotionAcademicStanding($student, [$result], ['Math','Science'])['complete'], false, 'missing Grade 12 subject blocks graduation');
echo "$tests student status policy tests passed.\n";
