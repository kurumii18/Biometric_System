<?php

/**
 * Senior high uses the school's trimester class programme.  These tables are
 * deliberately separate from student_subject_results: Junior High keeps its
 * Q1–Q4 records intact and earlier academic history is never rewritten.
 */
function ensureShsTermSchema(mysqli $conn): void
{
    $conn->query("CREATE TABLE IF NOT EXISTS shs_term_subjects (
        SCHOOL_YEAR VARCHAR(20) NOT NULL,
        GRADE TINYINT UNSIGNED NOT NULL,
        STRAND VARCHAR(20) NOT NULL,
        SECTION VARCHAR(80) NOT NULL,
        TERM TINYINT UNSIGNED NOT NULL,
        SUBJECT VARCHAR(120) NOT NULL,
        CREATED_AT TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (SCHOOL_YEAR,GRADE,STRAND,SECTION,TERM,SUBJECT),
        CONSTRAINT chk_shs_term_subjects_term CHECK (TERM BETWEEN 1 AND 3)
    )");
    $conn->query("CREATE TABLE IF NOT EXISTS student_shs_term_results (
        STUDENT_ID VARCHAR(50) NOT NULL,
        SCHOOL_YEAR VARCHAR(20) NOT NULL,
        GRADE TINYINT UNSIGNED NOT NULL,
        STRAND VARCHAR(20) NOT NULL,
        SECTION VARCHAR(80) NOT NULL,
        TERM TINYINT UNSIGNED NOT NULL,
        SUBJECT VARCHAR(120) NOT NULL,
        TERM_GRADE DECIMAL(5,2) NULL,
        RESULT VARCHAR(20) NOT NULL DEFAULT '',
        TEACHER_ID INT NULL,
        UPDATED_AT TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (STUDENT_ID,SCHOOL_YEAR,TERM,SUBJECT),
        KEY idx_shs_term_results_class (SCHOOL_YEAR,GRADE,STRAND,SECTION,TERM),
        CONSTRAINT chk_student_shs_term_results_term CHECK (TERM BETWEEN 1 AND 3)
    )");
}

function shsTermSubjectsForClass(mysqli $conn, string $schoolYear, int $grade, string $strand, string $section, ?int $term = null): array
{
    $sql = 'SELECT TERM,SUBJECT FROM shs_term_subjects WHERE SCHOOL_YEAR=? AND GRADE=? AND STRAND=? AND SECTION=?';
    if ($term !== null) $sql .= ' AND TERM=?';
    $sql .= ' ORDER BY TERM,SUBJECT';
    $stmt = $conn->prepare($sql);
    if ($term === null) $stmt->bind_param('siss', $schoolYear, $grade, $strand, $section);
    else $stmt->bind_param('sissi', $schoolYear, $grade, $strand, $section, $term);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

/** A completed SHS year is all assigned terms, never an inferred quarterly mark. */
function shsTermAcademicStanding(array $student, array $results, array $required): array
{
    $requiredKeys = [];
    foreach ($required as $item) {
        $term = (int) (is_array($item) ? ($item['TERM'] ?? 0) : 0);
        $subject = trim((string) (is_array($item) ? ($item['SUBJECT'] ?? '') : ''));
        if ($term >= 1 && $term <= 3 && $subject !== '') $requiredKeys[$term . '|' . mb_strtolower($subject)] = 'Term ' . $term . ': ' . $subject;
    }
    $byRequirement = [];
    foreach ($results as $result) {
        if ((int) ($result['GRADE'] ?? 0) !== (int) ($student['GRADE'] ?? 0)) continue;
        if ((string) ($result['STRAND'] ?? '') !== (string) ($student['STRAND'] ?? '')) continue;
        $term = (int) ($result['TERM'] ?? 0);
        $subject = trim((string) ($result['SUBJECT'] ?? ''));
        if ($term >= 1 && $term <= 3 && $subject !== '') $byRequirement[$term . '|' . mb_strtolower($subject)] = $result;
    }
    $issues = []; $missing = []; $incomplete = []; $failedSubjects = []; $grades = [];
    if (!$requiredKeys) $issues[] = 'Trimester curriculum requirements are not configured.';
    foreach ($requiredKeys as $key => $label) {
        $row = $byRequirement[$key] ?? null;
        if (!$row) { $missing[] = $label; continue; }
        $value = $row['TERM_GRADE'] ?? null;
        if ($value === null || $value === '' || !is_numeric($value) || (float) $value < 0 || (float) $value > 100 || trim((string) ($row['RESULT'] ?? '')) !== studentResultRemark((float) $value)) {
            $incomplete[] = $label;
            continue;
        }
        $grades[] = (float) $value;
        if ((float) $value < 75.0) $failedSubjects[] = $label;
    }
    if ($missing) $issues[] = 'Missing required trimester subject records.';
    if ($incomplete) $issues[] = 'Incomplete or inconsistent trimester grades.';
    $complete = !$issues && !$missing && !$incomplete;
    $average = $grades ? array_sum($grades) / count($grades) : null;
    $failed = count($failedSubjects);
    return [
        'complete' => $complete,
        'has_grades' => (bool) $grades,
        'issues' => $issues,
        'notes' => [],
        'missing_subjects' => $missing,
        'incomplete_subjects' => $incomplete,
        'failed' => $failed,
        'failed_subjects' => $failedSubjects,
        'decision' => $complete ? studentPromotionDecision($failed) : 'Academic records incomplete',
        'sum' => $grades ? (int) round(array_sum($grades) * 10000) : 0,
        'denominator' => count($grades),
        'average' => $average,
        'honor' => $complete && $average !== null && $average >= 90.0,
    ];
}
