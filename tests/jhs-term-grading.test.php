<?php
require_once __DIR__ . '/../includes/student-promotion-schema.php';
require_once __DIR__ . '/../includes/jhs-term-schema.php';

function jhsExpect(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
function jhsRow(int $term, string $subject, float $grade): array { return ['GRADE'=>8,'STRAND'=>'','TERM'=>$term,'SUBJECT'=>$subject,'TERM_GRADE'=>$grade,'RESULT'=>studentResultRemark($grade)]; }

$student=['GRADE'=>8,'STRAND'=>'']; $required=[]; $complete=[];
foreach ([1,2,3] as $term) foreach (['English','Math'] as $subject) { $required[]=['TERM'=>$term,'SUBJECT'=>$subject]; $complete[]=jhsRow($term,$subject,85); }
$standing=jhsTermAcademicStanding($student,$complete,$required);
jhsExpect($standing['complete'] && $standing['decision']==='Promoted','a complete three-term JHS record promotes');
jhsExpect(($standing['final_grades']['English'] ?? null) === 85.0,'JHS final grade is (Term 1 + Term 2 + Term 3) / 3');
$missing=jhsTermAcademicStanding($student,array_slice($complete,0,-1),$required);
jhsExpect(!$missing['complete'] && count($missing['missing_subjects'])===1,'a missing JHS term must never pass');
$failed=$complete; foreach ([0,2,4] as $index) $failed[$index]=jhsRow((int)$failed[$index]['TERM'],'English',70); $standing=jhsTermAcademicStanding($student,$failed,$required);
jhsExpect($standing['complete'] && $standing['failed']===1 && $standing['decision']==='Summer Class / Remedial','a failed three-term JHS final is retained in the decision');
echo "JHS trimester grading tests passed.\n";
