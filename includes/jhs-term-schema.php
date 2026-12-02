<?php
/**
 * Junior High's three-term gradebook.  It is intentionally separate from the
 * legacy Q1--Q4 table so existing grade history is never overwritten.
 */
function ensureJhsTermSchema(mysqli $conn): void
{
    $conn->query("CREATE TABLE IF NOT EXISTS jhs_term_subjects (
        SCHOOL_YEAR VARCHAR(20) NOT NULL, GRADE TINYINT UNSIGNED NOT NULL,
        STRAND VARCHAR(20) NOT NULL DEFAULT '', SECTION VARCHAR(80) NOT NULL,
        TERM TINYINT UNSIGNED NOT NULL, SUBJECT VARCHAR(120) NOT NULL,
        CREATED_AT TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (SCHOOL_YEAR,GRADE,STRAND,SECTION,TERM,SUBJECT),
        CONSTRAINT chk_jhs_term_subjects_term CHECK (TERM BETWEEN 1 AND 3)
    )");
    $conn->query("CREATE TABLE IF NOT EXISTS student_jhs_term_results (
        STUDENT_ID VARCHAR(50) NOT NULL, SCHOOL_YEAR VARCHAR(20) NOT NULL,
        GRADE TINYINT UNSIGNED NOT NULL, STRAND VARCHAR(20) NOT NULL DEFAULT '', SECTION VARCHAR(80) NOT NULL,
        TERM TINYINT UNSIGNED NOT NULL, SUBJECT VARCHAR(120) NOT NULL,
        TERM_GRADE DECIMAL(5,2) NULL, RESULT VARCHAR(20) NOT NULL DEFAULT '', TEACHER_ID INT NULL,
        UPDATED_AT TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (STUDENT_ID,SCHOOL_YEAR,TERM,SUBJECT),
        KEY idx_jhs_term_results_class (SCHOOL_YEAR,GRADE,STRAND,SECTION,TERM),
        CONSTRAINT chk_student_jhs_term_results_term CHECK (TERM BETWEEN 1 AND 3)
    )");
}

function jhsTermSubjectsForClass(mysqli $conn, string $schoolYear, int $grade, string $strand, string $section, ?int $term = null): array
{
    $sql = 'SELECT TERM,SUBJECT FROM jhs_term_subjects WHERE SCHOOL_YEAR=? AND GRADE=? AND STRAND=? AND SECTION=?';
    if ($term !== null) $sql .= ' AND TERM=?';
    $sql .= ' ORDER BY TERM,SUBJECT';
    $stmt = $conn->prepare($sql);
    if ($term === null) $stmt->bind_param('siss', $schoolYear, $grade, $strand, $section);
    else $stmt->bind_param('sissi', $schoolYear, $grade, $strand, $section, $term);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

/** Seed the standard eight advisory subjects only when this new class has none. */
function ensureJhsTermCurriculumForClass(mysqli $conn, string $schoolYear, int $grade, string $strand, string $section): void
{
    if ($grade < 7 || $grade > 10 || $schoolYear === '' || $section === '') return;
    if (jhsTermSubjectsForClass($conn, $schoolYear, $grade, $strand, $section)) return;
    $subjects = ['English','Filipino','Math','Science','Values Education','TLE','MAPEH','Araling Panlipunan'];
    $insert = $conn->prepare('INSERT IGNORE INTO jhs_term_subjects (SCHOOL_YEAR,GRADE,STRAND,SECTION,TERM,SUBJECT) VALUES (?,?,?,?,?,?)');
    foreach ([1,2,3] as $term) foreach ($subjects as $subject) {
        $insert->bind_param('sissis', $schoolYear, $grade, $strand, $section, $term, $subject);
        $insert->execute();
    }
}

function jhsTermAcademicStanding(array $student, array $results, array $required): array
{
    $requirements = []; $subjects = [];
    foreach ($required as $item) {
        $term=(int)($item['TERM'] ?? 0); $subject=trim((string)($item['SUBJECT'] ?? ''));
        if ($term >= 1 && $term <= 3 && $subject !== '') {
            $subjectKey=mb_strtolower($subject);
            $requirements[$term.'|'.$subjectKey]='Term '.$term.': '.$subject;
            $subjects[$subjectKey]=['subject'=>$subject,'terms'=>[]];
            $subjects[$subjectKey]['terms'][$term]=true;
        }
    }
    $records=[];
    foreach ($results as $row) {
        if ((int)($row['GRADE'] ?? 0)!==(int)($student['GRADE'] ?? 0) || (string)($row['STRAND'] ?? '') !== (string)($student['STRAND'] ?? '')) continue;
        $term=(int)($row['TERM'] ?? 0); $subject=trim((string)($row['SUBJECT'] ?? ''));
        if ($term >= 1 && $term <= 3 && $subject !== '') $records[$term.'|'.mb_strtolower($subject)]=$row;
    }
    $missing=[]; $incomplete=[]; $termGrades=[];
    foreach ($requirements as $key=>$label) {
        $row=$records[$key] ?? null;
        if (!$row) { $missing[]=$label; continue; }
        $grade=$row['TERM_GRADE'] ?? null;
        if ($grade===null || $grade==='' || !is_numeric($grade) || (float)$grade<0 || (float)$grade>100 || trim((string)($row['RESULT'] ?? ''))!==studentResultRemark((float)$grade)) { $incomplete[]=$label; continue; }
        [$term,$subjectKey]=explode('|',$key,2);
        $termGrades[$subjectKey][(int)$term]=(float)$grade;
    }
    $issues=[]; if (!$requirements) $issues[]='Trimester curriculum requirements are not configured.';
    if ($missing) $issues[]='Missing required trimester subject records.';
    if ($incomplete) $issues[]='Incomplete or inconsistent trimester grades.';
    $complete=!$issues && !$missing && !$incomplete; $finalGrades=[]; $failedSubjects=[];
    if ($complete) foreach ($subjects as $subjectKey=>$subject) {
        $marks=$termGrades[$subjectKey] ?? [];
        // Every JHS subject is taught in all three terms. Do not calculate a
        // final from fewer than three marks.
        if (count($marks)!==3) { $complete=false; $issues[]='Incomplete trimester grades.'; $incomplete[]=$subject['subject']; continue; }
        $final=round((($marks[1] ?? 0)+($marks[2] ?? 0)+($marks[3] ?? 0))/3,2);
        $finalGrades[$subject['subject']]=$final;
        if ($final<75) $failedSubjects[]=$subject['subject'];
    }
    $average=$finalGrades ? array_sum($finalGrades)/count($finalGrades) : null;
    return ['complete'=>$complete,'has_grades'=>(bool)$termGrades,'issues'=>$issues,'notes'=>[],'missing_subjects'=>$missing,'incomplete_subjects'=>$incomplete,'failed'=>count($failedSubjects),'failed_subjects'=>$failedSubjects,'final_grades'=>$finalGrades,'decision'=>$complete?studentPromotionDecision(count($failedSubjects)):'Academic records incomplete','sum'=>$finalGrades?(int)round(array_sum($finalGrades)*10000):0,'denominator'=>count($finalGrades),'average'=>$average,'honor'=>$complete && $average!==null && $average>=90];
}
