<?php
require_once __DIR__ . '/../includes/student-promotion-schema.php';
require_once __DIR__ . '/../includes/shs-term-schema.php';

function shsExpect(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
function shsRow(int $term, string $subject, float $grade): array { return ['GRADE'=>11,'STRAND'=>'Academic','TERM'=>$term,'SUBJECT'=>$subject,'TERM_GRADE'=>$grade,'RESULT'=>studentResultRemark($grade)]; }

$student=['GRADE'=>11,'STRAND'=>'Academic'];
$requirements=[['TERM'=>1,'SUBJECT'=>'General Mathematics'],['TERM'=>2,'SUBJECT'=>'General Mathematics'],['TERM'=>3,'SUBJECT'=>'Pre-Calculus']];
$complete=[shsRow(1,'General Mathematics',90),shsRow(2,'General Mathematics',88),shsRow(3,'Pre-Calculus',91)];
$standing=shsTermAcademicStanding($student,$complete,$requirements);
shsExpect($standing['complete'] && $standing['decision']==='Promoted','complete three-term record must promote');
$missing=shsTermAcademicStanding($student,array_slice($complete,0,2),$requirements);
shsExpect(!$missing['complete'] && count($missing['missing_subjects'])===1,'a missing term must never count as passing');
$failed=$complete; $failed[2]=shsRow(3,'Pre-Calculus',70);
$standing=shsTermAcademicStanding($student,$failed,$requirements);
shsExpect($standing['complete'] && $standing['failed']===1 && $standing['decision']==='Summer Class / Remedial','a recorded failed term must be retained in the decision');
$inconsistent=$complete; $inconsistent[1]['RESULT']='Passed'; $inconsistent[1]['TERM_GRADE']=70;
$standing=shsTermAcademicStanding($student,$inconsistent,$requirements);
shsExpect(!$standing['complete'] && count($standing['incomplete_subjects'])===1,'a mismatched remark must block promotion');
echo "SHS trimester grading tests passed.\n";
