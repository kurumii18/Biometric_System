<?php
require_once __DIR__ . '/promotion-planner.php';
require_once __DIR__ . '/shs-term-schema.php';

/** Grade 12 eligibility uses the configured curriculum for each recorded year. */
function studentGraduationEligibility(mysqli $conn, string $studentId): array
{
    ensureShsTermSchema($conn);
    $grades = $conn->prepare('SELECT * FROM student_subject_results WHERE TRIM(STUDENT_ID)=TRIM(?) AND GRADE IN (11,12) ORDER BY SCHOOL_YEAR DESC,GRADE,SUBJECT');
    $grades->bind_param('s', $studentId); $grades->execute();
    $rows = $grades->get_result()->fetch_all(MYSQLI_ASSOC);
    $attempts = [];
    foreach ($rows as $row) $attempts[(int)$row['GRADE']][(string)$row['SCHOOL_YEAR']][] = $row;
    $termGrades = $conn->prepare('SELECT * FROM student_shs_term_results WHERE TRIM(STUDENT_ID)=TRIM(?) AND GRADE IN (11,12) ORDER BY SCHOOL_YEAR DESC,GRADE,TERM,SUBJECT');
    $termGrades->bind_param('s', $studentId); $termGrades->execute();
    $termRows = $termGrades->get_result()->fetch_all(MYSQLI_ASSOC);
    $termAttempts = [];
    foreach ($termRows as $row) $termAttempts[(int)$row['GRADE']][(string)$row['SCHOOL_YEAR']][] = $row;
    $resolved = []; $blockers = [];
    foreach ([11,12] as $grade) {
        $qualified = null;
        $years = array_unique(array_merge(array_keys($attempts[$grade] ?? []), array_keys($termAttempts[$grade] ?? [])));
        rsort($years, SORT_STRING);
        foreach ($years as $year) {
            $results = $attempts[$grade][$year] ?? [];
            $terms = $termAttempts[$grade][$year] ?? [];
            $seed = $terms[0] ?? $results[0] ?? [];
            $strand = (string)($seed['STRAND'] ?? '');
            $section = (string)($seed['SECTION'] ?? '');
            $termSubjects = shsTermSubjectsForClass($conn, $year, $grade, $strand, $section);
            if ($termSubjects) {
                $standing = shsTermAcademicStanding(['GRADE'=>$grade,'STRAND'=>$strand], $terms, $termSubjects);
                if ($standing['complete'] && $standing['failed'] === 0) { $qualified = ['year'=>$year,'standing'=>$standing]; break; }
                continue;
            }
            $required = $conn->prepare('SELECT SUBJECT FROM promotion_required_subjects WHERE SCHOOL_YEAR=? AND GRADE=? AND STRAND=? ORDER BY SUBJECT');
            $required->bind_param('sis', $year, $grade, $strand); $required->execute();
            $subjects = array_column($required->get_result()->fetch_all(MYSQLI_ASSOC), 'SUBJECT');
            $standing = promotionAcademicStanding(['GRADE'=>$grade,'STRAND'=>$strand], $results, $subjects);
            if ($standing['complete'] && $standing['failed'] === 0) { $qualified = ['year'=>$year,'standing'=>$standing]; break; }
        }
        if (!$qualified) $blockers[] = "Grade {$grade} has no complete passing curriculum record.";
        else $resolved[$grade] = $qualified;
    }
    $payload = ['student_id'=>$studentId,'records'=>$resolved,'blockers'=>$blockers];
    $payload['eligible'] = !$blockers;
    $payload['fingerprint'] = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    return $payload;
}

function validGraduationApproval(mysqli $conn, string $studentId, string $schoolYear, string $fingerprint): bool
{
    $stmt = $conn->prepare("SELECT 1 FROM student_graduation_approvals WHERE STUDENT_ID=? AND SCHOOL_YEAR=? AND STATUS='Approved' AND ELIGIBILITY_FINGERPRINT=?");
    $stmt->bind_param('sss', $studentId, $schoolYear, $fingerprint); $stmt->execute();
    return (bool)$stmt->get_result()->fetch_assoc();
}
