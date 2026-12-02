<?php
/** Advisory ownership diagnostics; subject-teaching coverage is not used. */
function teacherAssignmentDiagnostics(array $teachers, array $advisories, array $subjects, array $sections, array $students, array $required): array
{
    $active = []; $catalog = []; $byTeacher = []; $bySection = []; $issues = []; $coverage = [];
    foreach ($teachers as $teacher) if ($teacher['TEACHER_STATUS']==='Active') $active[(int)$teacher['TEACHER_ID']]=$teacher;
    foreach ($sections as $section) if ((int)$section['IS_ACTIVE']) $catalog[(int)$section['SECTION_ID']]=$section;
    foreach ($advisories as $assignment) {
        $teacherId=(int)$assignment['TEACHER_ID']; $sectionId=(int)$assignment['SECTION_ID'];
        if (!isset($active[$teacherId]) || $assignment['RELEASED_AT']!==null) continue;
        $byTeacher[$teacherId][]=$sectionId;
        if (isset($catalog[$sectionId])) $bySection[$sectionId][]=$teacherId;
    }
    foreach ($active as $id=>$teacher) {
        $owned=$byTeacher[$id] ?? [];
        if (!$owned) $issues[]=['student'=>'','name'=>$teacher['TEACHER_NAME'],'reason'=>'Missing advisory assignment for the active school year.'];
        elseif (count($owned)!==1 || !isset($catalog[$owned[0]])) $issues[]=['student'=>'','name'=>$teacher['TEACHER_NAME'],'reason'=>'Advisory ownership needs review: choose exactly one active section for this teacher and school year.'];
    }
    foreach ($catalog as $id=>$section) {
        $count=count($bySection[$id] ?? []);
        if ($count!==1) $issues[]=['student'=>'','name'=>'Grade '.$section['GRADE'].' '.$section['STRAND'].' / '.$section['SECTION'],
            'reason'=>$count ? 'Advisory conflict: several active advisers own this section.' : 'Missing advisory assignment: this section has no active adviser for this school year.'];
    }
    return ['active_teachers'=>count($active),'assigned_teachers'=>count($byTeacher),'active_sections'=>count($catalog),
        'advisory_reviews'=>$issues,'missing_subject_assignments'=>[]];
}
