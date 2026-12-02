<?php
require_once __DIR__ . '/sectioning.php';
require_once __DIR__ . '/student-promotion-schema.php';
require_once __DIR__ . '/promotion-policy-schema.php';
require_once __DIR__ . '/teacher-assignment-audit.php';
require_once __DIR__ . '/shs-term-schema.php';
require_once __DIR__ . '/jhs-term-schema.php';

function validPromotionSchoolYear(string $year): bool
{
    return preg_match('/^(\d{4})-(\d{4})$/', $year, $parts) && (int)$parts[2] === (int)$parts[1]+1;
}

/** Resolve a recorded final grade, or the available-quarter fallback. */
function promotionResultGrade(array $result): ?float
{
    // Prefer the exact four-quarter average when it is available. Stored final
    // grades are display-rounded in older records and must not promote an
    // 89.9975 GWA into the 90.00 honor threshold.
    $quarters = [];
    foreach (['Q1_GRADE', 'Q2_GRADE', 'Q3_GRADE', 'Q4_GRADE'] as $column) {
        $value = $result[$column] ?? null;
        if ($value !== null && $value !== '' && is_numeric($value)
            && (float) $value >= 0 && (float) $value <= 100) {
            $quarters[] = (float) $value;
        }
    }
    if (count($quarters) === 4) return array_sum($quarters) / 4;

    $final = $result['FINAL_GRADE'] ?? null;
    if ($final !== null && $final !== '' && is_numeric($final)
        && (float) $final >= 0 && (float) $final <= 100) {
        return (float) $final;
    }

    return $quarters ? array_sum($quarters) / count($quarters) : null;
}

/** Compute an annual standing without ever treating absent academic data as passing. */
function promotionAcademicStanding(array $student, array $results, array $required = []): array
{
    $requiredKeys = [];
    foreach ($required as $subject) {
        $name = is_array($subject) ? ($subject['SUBJECT'] ?? '') : $subject;
        $key = mb_strtolower(trim((string) $name));
        if ($key !== '') $requiredKeys[$key] = trim((string) $name);
    }
    $bySubject = [];
    foreach ($results as $result) {
        if ((int)($result['GRADE'] ?? $student['GRADE'] ?? 0) !== (int)($student['GRADE'] ?? 0)) continue;
        if ((string)($result['STRAND'] ?? '') !== (string)($student['STRAND'] ?? '')) continue;
        $key = mb_strtolower(trim((string)($result['SUBJECT'] ?? '')));
        if ($key !== '') $bySubject[$key] = $result;
    }
    $issues = []; $missing = []; $incomplete = []; $graded = []; $failed = 0; $failedSubjects = [];
    if (!$requiredKeys) $issues[] = 'Curriculum requirements are not configured.';
    foreach ($requiredKeys as $key => $label) {
        $result = $bySubject[$key] ?? null;
        if (!$result) { $missing[] = $label; continue; }
        $quarters = [];
        foreach (['Q1_GRADE','Q2_GRADE','Q3_GRADE','Q4_GRADE'] as $column) {
            $value = $result[$column] ?? null;
            if ($value === null || $value === '' || !is_numeric($value) || (float)$value < 0 || (float)$value > 100) { $quarters = []; break; }
            $quarters[] = (float)$value;
        }
        $final = $result['FINAL_GRADE'] ?? null;
        $expected = $quarters ? array_sum($quarters) / 4 : null;
        $remark = trim((string)($result['RESULT'] ?? ''));
        if ($expected === null || $final === null || $final === '' || !is_numeric($final) || abs((float)$final - $expected) > 0.02 || $remark !== studentResultRemark($expected)) {
            $incomplete[] = $label; continue;
        }
        $graded[] = $expected;
        if ($expected < 75.00) { $failed++; $failedSubjects[] = $label; }
    }
    if ($missing) $issues[] = 'Missing required subject records.';
    if ($incomplete) $issues[] = 'Incomplete or inconsistent quarterly grades.';
    $gradedCount = count($graded); $average = $gradedCount ? array_sum($graded) / $gradedCount : null;
    $complete = !$issues && !$missing && !$incomplete;

    return [
        'complete' => $complete,
        'has_grades' => $gradedCount > 0,
        'issues' => $issues,
        'notes' => [],
        'missing_subjects' => $missing,
        'incomplete_subjects' => $incomplete,
        'failed' => $failed,
        'failed_subjects' => $failedSubjects,
        'decision' => $complete ? studentPromotionDecision($failed) : 'Academic records incomplete',
        'sum' => $gradedCount > 0 ? (int) round(array_sum($graded) * 10000) : 0,
        'denominator' => $gradedCount,
        'average' => $average,
        'honor' => $complete && $average !== null && $average >= 90.00,
    ];
}

/**
 * The current school policy uses administrator-approved retention requests,
 * not teacher-entered marks, for yearly progression. Grade tables remain as
 * read-only history and must not block a normal promotion review.
 */
function promotionReasonOnlyStanding(): array
{
    return [
        'complete' => true,
        'has_grades' => false,
        'issues' => [],
        'notes' => [],
        'missing_subjects' => [],
        'incomplete_subjects' => [],
        'failed' => 0,
        'failed_subjects' => [],
        'decision' => 'Promoted',
        'sum' => 0,
        'denominator' => 0,
        'average' => null,
        'honor' => false,
    ];
}

/** Read-only unless requested to lock rows by the transactional runner. No DDL or backfills. */
function promotionContext(mysqli $conn, string $year, bool $lock = false): array
{
    if (!validPromotionSchoolYear($year)) throw new RuntimeException('The active school year is invalid.');
    $suffix = $lock ? ' FOR UPDATE' : '';
    $setting = $conn->query('SELECT ACTIVE_SCHOOL_YEAR FROM school_year_settings WHERE ID=1'.$suffix)->fetch_assoc();
    if (($setting['ACTIVE_SCHOOL_YEAR'] ?? '') !== $year) throw new RuntimeException('The school year changed. Refresh the preview.');
    $students = $conn->query("SELECT * FROM students WHERE ENROLLMENT_STATUS='Enrolled' AND COALESCE(IS_ARCHIVED,0)=0 AND COALESCE(STUDENT_STATUS,'Active')<>'Archived' AND GRADE BETWEEN 7 AND 12 ORDER BY STUDENT_ID".$suffix)->fetch_all(MYSQLI_ASSOC);
    $archiveStudents = $conn->query("SELECT * FROM students WHERE ENROLLMENT_STATUS IN ('Transferred','Dropped','Expelled','Kickout') AND COALESCE(IS_ARCHIVED,0)=0 ORDER BY STUDENT_ID".$suffix)->fetch_all(MYSQLI_ASSOC);
    $stmt = $conn->prepare('SELECT * FROM student_subject_results WHERE SCHOOL_YEAR=? ORDER BY STUDENT_ID'.$suffix);
    $stmt->bind_param('s',$year); $stmt->execute(); $results = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $termStmt = $conn->prepare('SELECT * FROM student_shs_term_results WHERE SCHOOL_YEAR=? ORDER BY STUDENT_ID,TERM,SUBJECT'.$suffix);
    $termStmt->bind_param('s',$year); $termStmt->execute(); $termResults = $termStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $termRequiredStmt = $conn->prepare('SELECT GRADE,STRAND,SECTION,TERM,SUBJECT FROM shs_term_subjects WHERE SCHOOL_YEAR=? ORDER BY GRADE,STRAND,SECTION,TERM,SUBJECT'.$suffix);
    $termRequiredStmt->bind_param('s',$year); $termRequiredStmt->execute(); $termRequired = $termRequiredStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $jhsTermStmt = $conn->prepare('SELECT * FROM student_jhs_term_results WHERE SCHOOL_YEAR=? ORDER BY STUDENT_ID,TERM,SUBJECT'.$suffix);
    $jhsTermStmt->bind_param('s',$year); $jhsTermStmt->execute(); $jhsTermResults = $jhsTermStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $jhsRequiredStmt = $conn->prepare('SELECT GRADE,STRAND,SECTION,TERM,SUBJECT FROM jhs_term_subjects WHERE SCHOOL_YEAR=? ORDER BY GRADE,STRAND,SECTION,TERM,SUBJECT'.$suffix);
    $jhsRequiredStmt->bind_param('s',$year); $jhsRequiredStmt->execute(); $jhsTermRequired = $jhsRequiredStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $retentionFlags = studentRetentionFlags($conn, $year);
    $sections = $conn->query('SELECT * FROM sections ORDER BY GRADE,STRAND,SORT_ORDER,SECTION_ID'.$suffix)->fetch_all(MYSQLI_ASSOC);
    $honors = $conn->query('SELECT * FROM promotion_honor_sections ORDER BY GRADE,STRAND'.$suffix)->fetch_all(MYSQLI_ASSOC);
    $manualHonorIds = [];
    if ($conn->query("SHOW TABLES LIKE 'student_honor_designations'")->num_rows) {
        $honorStmt = $conn->prepare('SELECT STUDENT_ID FROM student_honor_designations WHERE SCHOOL_YEAR=? ORDER BY STUDENT_ID'.$suffix);
        $honorStmt->bind_param('s', $year); $honorStmt->execute();
        foreach ($honorStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) $manualHonorIds[] = trim((string) $row['STUDENT_ID']);
    }
    $teachers = $conn->query('SELECT TEACHER_ID,TEACHER_NAME,TEACHER_STATUS FROM teachers ORDER BY TEACHER_ID'.$suffix)->fetch_all(MYSQLI_ASSOC);
    $advisoryStmt = $conn->prepare('SELECT TEACHER_ID,SECTION_ID,RELEASED_AT FROM teacher_advisory_assignments WHERE SCHOOL_YEAR=?'.$suffix);
    $advisoryStmt->bind_param('s',$year); $advisoryStmt->execute(); $advisories = $advisoryStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $requiredStmt = $conn->prepare('SELECT GRADE,STRAND,SUBJECT FROM promotion_required_subjects WHERE SCHOOL_YEAR=? ORDER BY GRADE,STRAND,SUBJECT'.$suffix);
    $requiredStmt->bind_param('s',$year); $requiredStmt->execute(); $required = $requiredStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $capacity = $conn->query('SELECT DEFAULT_CAPACITY FROM section_settings WHERE ID=1'.$suffix)->fetch_assoc();
    return ['year'=>$year,'students'=>$students,'archive_students'=>$archiveStudents,'results'=>$results,'term_results'=>$termResults,'term_required'=>$termRequired,'jhs_term_results'=>$jhsTermResults,'jhs_term_required'=>$jhsTermRequired,'retention_flags'=>$retentionFlags,'sections'=>$sections,'honors'=>$honors,
        'teachers'=>$teachers,'advisories'=>$advisories,'subject_assignments'=>[],'required'=>$required,
        'manual_honor_ids'=>$manualHonorIds,'default'=>(int)($capacity['DEFAULT_CAPACITY'] ?? 40)];
}

/** Default one-to-one promotion targets. Grade 10 is routed per student. */
function promotionDefaultTargets(array $students): array
{
    $sources = [];
    foreach ($students as $student) {
        if (($student['ENROLLMENT_STATUS'] ?? '')!=='Enrolled' || !empty($student['IS_ARCHIVED'])) continue;
        $grade = (int)$student['GRADE']; $strand = $student['STRAND'];
        if ($grade >= 12 || $grade === 10) continue;
        $sources[$grade.'|'.$strand] = ['from_grade'=>$grade,'from_strand'=>$strand,'targets'=>[]];
    }
    foreach ($sources as $key=>&$source) {
        $grade = $source['from_grade'];
        $source['targets'][] = ['strand'=>$grade===11 ? $source['from_strand'] : ''];
    }
    unset($source); ksort($sources);
    return array_values($sources);
}

function promotionValidatedTargets(array $posted): array
{
    $targets=normalisePromotionPlans($posted, static function(string $message): void { throw new RuntimeException($message); });
    usort($targets,static fn(array $left,array $right): int=>
        ((int)$left['FROM_GRADE'] <=> (int)$right['FROM_GRADE'])
        ?: strcmp($left['FROM_STRAND'],$right['FROM_STRAND']) ?: strcmp($left['TO_STRAND'],$right['TO_STRAND']));
    return $targets;
}

/** Pure plan: no student updates and no section creation. */
function buildPromotionPlan(array $context, array $targets, array $choices = []): array
{
    if ($context['default'] < 1) throw new RuntimeException('Configure a positive default section capacity.');
    $byStudent = []; $targetMap = []; $honorIds = [];
    foreach ($context['results'] as $result) $byStudent[trim($result['STUDENT_ID'])][] = $result;
    $termByStudent = []; $termRequirements = [];
    foreach (($context['term_results'] ?? []) as $result) $termByStudent[trim($result['STUDENT_ID'])][] = $result;
    foreach (($context['term_required'] ?? []) as $required) $termRequirements[(int)$required['GRADE'].'|'.$required['STRAND'].'|'.$required['SECTION']][] = $required;
    $jhsTermByStudent = []; $jhsTermRequirements = [];
    foreach (($context['jhs_term_results'] ?? []) as $result) $jhsTermByStudent[trim($result['STUDENT_ID'])][] = $result;
    foreach (($context['jhs_term_required'] ?? []) as $required) $jhsTermRequirements[(int)$required['GRADE'].'|'.$required['STRAND'].'|'.$required['SECTION']][] = $required;
    foreach ($targets as $target) $targetMap[$target['FROM_GRADE'].'|'.$target['FROM_STRAND']][] = $target;
    foreach ($context['honors'] as $row) $honorIds[$row['GRADE'].'|'.$row['STRAND']] = (int)$row['SECTION_ID'];
    $outcomes = is_array($choices['outcomes'] ?? null) ? $choices['outcomes'] : [];
    $archiveReasons = is_array($choices['archive_reasons'] ?? null) ? $choices['archive_reasons'] : [];
    $strandChoices = is_array($choices['strand_choices'] ?? null) ? $choices['strand_choices'] : [];
    $honorSectionChoices = is_array($choices['honor_sections'] ?? null) ? $choices['honor_sections'] : [];
    $manualHonorLookup = array_fill_keys(array_map('strval', $context['manual_honor_ids'] ?? []), true);
    $sectioningSeed = filter_var($choices['sectioning_seed'] ?? null, FILTER_VALIDATE_INT);
    if ($sectioningSeed === null) {
        $sectioningSeed = hexdec(substr(hash('sha256', (string) ($context['year'] ?? 'rollover')), 0, 7)) + 1;
    }
    if ($sectioningSeed === false || $sectioningSeed < 1 || $sectioningSeed > 2147483646) {
        throw new RuntimeException('The sectioning preview expired. Refresh and review the rollover again.');
    }
    $requireGrade10Strands = !empty($choices['require_grade10_strands']);
    $retentionFlags = is_array($context['retention_flags'] ?? null) ? $context['retention_flags'] : [];
    $plan = ['year'=>$context['year'],'students'=>[],'archives'=>[],'destinations'=>[],'retained_destinations'=>[],'pending_strand'=>[],'reviews'=>[],
        'summary'=>['promoted'=>0,'honor'=>0,'regular'=>0,'retained'=>0,'remedial'=>0,'graduated'=>0,'transferred'=>0,'dropped'=>0,'expelled'=>0,'incomplete'=>0,'pending_strand'=>0],
        'targets'=>$targets,'choices'=>['outcomes'=>$outcomes,'archive_reasons'=>$archiveReasons,'strand_choices'=>$strandChoices,'honor_sections'=>$honorSectionChoices],
        'assignment_diagnostics'=>teacherAssignmentDiagnostics(
            $context['teachers'] ?? [], $context['advisories'] ?? [], $context['subject_assignments'] ?? [],
            $context['sections'] ?? [], $context['students'] ?? [], $context['required'] ?? [],
        ),
        'blocked'=>false, 'academic_incomplete'=>false];

    $sectionsByDestination = []; $knownNames = [];
    foreach ($context['sections'] as $section) {
        $knownNames[strtolower($section['SECTION'])] = true;
        if (!(int) $section['IS_ACTIVE']) continue;
        $sectionsByDestination[$section['GRADE'].'|'.$section['STRAND']][] = $section;
    }
    foreach ($sectionsByDestination as &$destinationSections) {
        usort($destinationSections, static fn(array $left, array $right): int =>
            ((int) ($left['SORT_ORDER'] ?? 0) <=> (int) ($right['SORT_ORDER'] ?? 0))
            ?: ((int) $left['SECTION_ID'] <=> (int) $right['SECTION_ID'])
            ?: strcmp((string) $left['SECTION'], (string) $right['SECTION']));
    }
    unset($destinationSections);

    $sources = []; $retainedPools = []; $occupied = [];
    foreach ($context['students'] as $student) {
        if ($student['ENROLLMENT_STATUS'] !== 'Enrolled' || !empty($student['IS_ARCHIVED'])) continue;
        $id = trim($student['STUDENT_ID']); $key = $student['GRADE'].'|'.$student['STRAND'];
        $requiredSubjects = array_values(array_map(
            static fn(array $required): string => (string)$required['SUBJECT'],
            array_filter($context['required'] ?? [], static fn(array $required): bool =>
                (int)($required['GRADE'] ?? 0) === (int)$student['GRADE']
                && (string)($required['STRAND'] ?? '') === (string)$student['STRAND'])
        ));
        $termRequiredSubjects = $termRequirements[(int)$student['GRADE'].'|'.$student['STRAND'].'|'.$student['SECTION']] ?? [];
        $jhsTermRequiredSubjects = $jhsTermRequirements[(int)$student['GRADE'].'|'.$student['STRAND'].'|'.$student['SECTION']] ?? [];
        $standing = promotionReasonOnlyStanding();
        if (!$standing['complete']) {
            $plan['academic_incomplete'] = true;
            $plan['summary']['incomplete']++;
            $reason = implode(' ', array_merge($standing['issues'], $standing['missing_subjects'], $standing['incomplete_subjects']));
            $plan['reviews'][] = ['student'=>$id, 'name'=>$student['STUDENT_NAME'], 'reason'=>$reason ?: 'Academic records incomplete.'];
        }
        // Grade 12 completion requires passing the assigned subjects. Unlike
        // lower grades, a failed Grade 12 subject keeps the learner in Grade
        // 12 instead of sending them through graduation/archive.
        if ((int) $student['GRADE'] === 12 && (!$standing['complete'] || $standing['failed'] > 0)) {
            $standing['decision'] = 'Retained';
            $standing['grade12_failed'] = $standing['failed'] > 0;
            $standing['grade12_incomplete'] = !$standing['complete'];
        }
        $override = trim((string) ($outcomes[$id] ?? ''));
        $allowedOutcomes = (int) $student['GRADE'] === 12 ? [''] : ['', 'Retained'];
        if (!in_array($override, $allowedOutcomes, true)) {
            throw new RuntimeException('Invalid promotion outcome for '.$id.'.');
        }
        $persistedRetention = (int) $student['GRADE'] >= 7 && (int) $student['GRADE'] <= 12
            && !empty($retentionFlags[$id]);
        if ($persistedRetention || $override === 'Retained') {
            $standing['decision'] = 'Retained';
            $standing['manual_retained'] = !$persistedRetention;
            $standing['teacher_retained'] = $persistedRetention;
        }
        $plan['students'][$id] = ['student'=>$student,'standing'=>$standing,'placement'=>null];

        if ($standing['decision'] === 'Retained') {
            $plan['summary']['retained']++;
            // Retained learners stay in their source grade and are sectioned
            // before promotion destinations reserve their remaining seats.
            if ((int) $student['GRADE'] >= 7 && (int) $student['GRADE'] <= 12) {
                $retainedPools[$key][] = $id;
            }
            continue;
        }
        // Passing Grade 12 learners close out and never enter next year's
        // sectioning pipeline. Learners with failed subjects were retained
        // above and stay in their current Grade 12 placement.
        if ((int) $student['GRADE'] === 12) {
            $plan['summary']['graduated']++;
            continue;
        }
        if ((int) $student['GRADE'] === 10) {
            $postedStrand = $strandChoices[$id] ?? '';
            $strand = is_string($postedStrand) ? trim($postedStrand) : '';
            // Grade 10 completers must not be presumed to have chosen a
            // Grade 11 strand. During an administrator-reviewed rollover,
            // advance them in a pending, unassigned state until the learner's
            // choice is recorded. The non-review fallback remains for legacy
            // callers that do not request this safeguard.
            if ($strand === '' && $requireGrade10Strands) {
                $standing['decision'] = 'Pending strand selection';
                $plan['students'][$id]['standing'] = $standing;
                $plan['pending_strand'][$id] = $plan['students'][$id];
                $plan['summary']['pending_strand']++;
                // The learner has passed Grade 10 and is promoted to Grade
                // 11; only the senior-high strand and section remain pending.
                $plan['summary']['promoted']++;
                continue;
            }
            if ($strand === '') $strand = 'Academic';
            if (!in_array($strand, ['Academic','Techpro'], true)) throw new RuntimeException('Choose Academic or Techpro for Grade 10 student '.$id.'.');
            $destinationKey = '11|'.$strand;
            $plan['destinations'][$destinationKey] ??= ['grade'=>11,'strand'=>$strand,'ids'=>[]];
            $plan['destinations'][$destinationKey]['ids'][] = $id;
            continue;
        }
        $sources[$key][] = $id;
    }

    foreach (($context['archive_students'] ?? []) as $student) {
        $id = trim((string) $student['STUDENT_ID']);
        $status = (string) $student['ENROLLMENT_STATUS'];
        if (!in_array($status, ['Transferred','Dropped','Expelled','Kickout'], true)) continue;
        $plan['archives'][$id] = [
            'student' => $student,
            'reason' => $status,
            'standing' => ['average' => null, 'decision' => $status],
            'placement' => null,
        ];
        $plan['summary'][strtolower($status)]++;
    }

    foreach ($sources as $key => $ids) {
        if (!isset($targetMap[$key])) throw new RuntimeException('Every eligible source grade must have a promotion target.');
        sort($ids, SORT_STRING);
        $sourceTargets = $targetMap[$key];
        if (count($sourceTargets) !== 1) throw new RuntimeException('Every eligible source grade must have one promotion target.');
        $target = $sourceTargets[0];
        $destinationKey = $target['TO_GRADE'].'|'.$target['TO_STRAND'];
        if (!isset($plan['destinations'][$destinationKey])) {
            $plan['destinations'][$destinationKey] = [
                'grade'=>(int) $target['TO_GRADE'],
                'strand'=>$target['TO_STRAND'],
                'ids'=>[],
            ];
        }
        $plan['destinations'][$destinationKey]['ids'] = array_merge(
            $plan['destinations'][$destinationKey]['ids'], $ids,
        );
    }

    foreach ($honorSectionChoices as $destinationKey => $sectionId) {
        if (!is_string($destinationKey) || !isset($plan['destinations'][$destinationKey])
            || !ctype_digit((string) $sectionId)
            || !array_intersect($plan['destinations'][$destinationKey]['ids'] ?? [], array_keys($manualHonorLookup))) {
            throw new RuntimeException('Choose an honor section only for a destination with selected honor students.');
        }
    }

    // Retention pools are deliberately separate from promotion destinations:
    // learners do not enter honor/regular eligibility chunking, but their
    // same-grade placement still reserves real capacity for incoming students.
    foreach ($retainedPools as $key => $ids) {
        [$poolGrade, $poolStrand] = explode('|', $key, 2);
        $poolGrade = (int) $poolGrade;
        sort($ids, SORT_STRING);
        $sections = $sectionsByDestination[$key] ?? [];
        $poolHonorId = $honorIds[$key] ?? 0;
        if ($poolHonorId > 0) {
            $sections = array_values(array_filter(
                $sections,
                static fn(array $section): bool => (int) $section['SECTION_ID'] !== $poolHonorId,
            ));
        }
        foreach ($sections as &$section) {
            $section['EXISTING_COUNT'] = count($occupied[$key.'|'.$section['SECTION']] ?? []);
        }
        unset($section);
        $available = 0;
        foreach ($sections as $section) {
            $available += max(0, sectionCapacity($section, $context['default']) - (int) $section['EXISTING_COUNT']);
        }
        $next = count($sectionsByDestination[$key] ?? []) + 1;
        while ($available < count($ids)) {
            do { $name = generatedSectionName($poolGrade, $poolStrand, $next++); }
            while (isset($knownNames[strtolower($name)]));
            $knownNames[strtolower($name)] = true;
            $sections[] = [
                'SECTION_ID'=>0,'SECTION'=>$name,'GRADE'=>$poolGrade,'STRAND'=>$poolStrand,
                'CAPACITY'=>$context['default'],'SORT_ORDER'=>1000 + $next,
                'EXISTING_COUNT'=>0,'VIRTUAL'=>true,
            ];
            $available += $context['default'];
        }
        $groups = assignStudentsToSections($ids, $sections, $context['default']);
        $groups = array_values(array_filter(
            $groups,
            static fn(array $group): bool => !empty($group['students']) || empty($group['section']['VIRTUAL']),
        ));
        foreach ($groups as $group) {
            $sectionName = (string) $group['section']['SECTION'];
            foreach ($group['students'] as $id) {
                $plan['students'][$id]['placement'] = [
                    'GRADE'=>$poolGrade,
                    'STRAND'=>$poolStrand,
                    'SECTION'=>$sectionName,
                ];
                $occupied[$key.'|'.$sectionName][] = $id;
            }
        }
        $plan['retained_destinations'][$key] = [
            'grade'=>$poolGrade,
            'strand'=>$poolStrand,
            'groups'=>$groups,
        ];
    }

    foreach ($plan['destinations'] as $key => &$destination) {
        $sections = $sectionsByDestination[$key] ?? [];
        foreach ($sections as &$section) {
            $section['EXISTING_COUNT'] = count($occupied[$key.'|'.$section['SECTION']] ?? []);
        }
        unset($section);

        $ids = $destination['ids'];
        sort($ids, SORT_STRING);

        // The administrator's honor list determines Section 1. Remaining
        // learners are randomized and evenly split across two other sections.
        $honor = null;
        $honorId = isset($honorSectionChoices[$key]) && ctype_digit((string) $honorSectionChoices[$key])
            ? (int) $honorSectionChoices[$key] : ($honorIds[$key] ?? 0);
        if ($honorId > 0 && !array_filter($sections, static fn(array $section): bool => (int) $section['SECTION_ID'] === $honorId)) {
            throw new RuntimeException('Choose an active honor section for each destination.');
        }
        foreach ($sections as $section) {
            if ($honorId > 0 && (int) $section['SECTION_ID'] === $honorId) { $honor = $section; break; }
        }
        if (!$honor && $sections) $honor = $sections[0];
        if (!$honor && $ids) {
            $next = 1;
            do { $name = generatedSectionName($destination['grade'], $destination['strand'], $next++); }
            while (isset($knownNames[strtolower($name)]));
            $knownNames[strtolower($name)] = true;
            $honor = ['SECTION_ID'=>0,'SECTION'=>$name,'GRADE'=>$destination['grade'],'STRAND'=>$destination['strand'],
                'CAPACITY'=>$context['default'],'SORT_ORDER'=>0,'IS_HONOR'=>true,'EXISTING_COUNT'=>0,'VIRTUAL'=>true];
            $sections[] = $honor;
        }
        foreach ($sections as &$section) {
            $section['IS_HONOR'] = $honor !== null && $section['SECTION'] === $honor['SECTION']
                && (int) $section['SECTION_ID'] === (int) $honor['SECTION_ID'];
        }
        unset($section);

        $regularSections = array_values(array_filter(
            $sections,
            static fn(array $section): bool => empty($section['IS_HONOR']),
        ));
        $regularSections = array_slice($regularSections, 0, 2);
        $regularIndex = count($sections) + 1;
        while (count($regularSections) < 2) {
            do { $name = generatedSectionName($destination['grade'], $destination['strand'], $regularIndex++); }
            while (isset($knownNames[strtolower($name)]));
            $knownNames[strtolower($name)] = true;
            $regularSections[] = [
                'SECTION_ID'=>0,'SECTION'=>$name,'GRADE'=>$destination['grade'],'STRAND'=>$destination['strand'],
                'CAPACITY'=>$context['default'],'SORT_ORDER'=>1000 + $regularIndex,'IS_HONOR'=>false,
                'EXISTING_COUNT'=>0,'VIRTUAL'=>true,
            ];
        }

        if (!$honor) throw new RuntimeException('Section 1 could not be prepared for the destination grade.');
        $destination['honor_section'] = $honor;

        // Honor placement is manual; a high average alone never overrides the
        // administrator's honor selection.
        $gwaByStudent = [];
        foreach ($ids as $id) $gwaByStudent[$id] = $plan['students'][$id]['standing']['average'];
        $regular = array_values(array_filter($ids, static fn(string $id): bool => !isset($manualHonorLookup[$id])));
        usort($ids, static fn(string $left, string $right): int =>
            strcmp(hash('sha256', $sectioningSeed.'|'.$key.'|'.$left), hash('sha256', $sectioningSeed.'|'.$key.'|'.$right)));

        $available = 0;
        foreach ($regularSections as $section) {
            $available += max(0, sectionCapacity($section, $context['default']) - $section['EXISTING_COUNT']);
        }
        if ($available < count($regular)) throw new RuntimeException('The two regular sections do not have enough available seats. Increase their capacities before rollover.');

        $sectioned = assignStudentsByAcademicSections(
            $ids, array_merge([$honor], $regularSections), $gwaByStudent, $context['default'],
            array_values(array_filter($ids, static fn(string $id): bool => isset($manualHonorLookup[$id]))),
            true,
        );
        $qualified = $sectioned['honor'];
        $regular = $sectioned['regular'];
        // Keep the plan limited to the chosen honor section and two regular
        // sections; empty virtual sections are not written to the database.
        $groups = array_values(array_filter(
            $sectioned['groups'],
            static fn(array $group): bool => !empty($group['students']) || empty($group['section']['VIRTUAL']),
        ));
        foreach ($groups as $group) {
            foreach ($group['students'] as $id) {
                $plan['students'][$id]['placement'] = [
                    'GRADE'=>$destination['grade'],
                    'STRAND'=>$destination['strand'],
                    'SECTION'=>$group['section']['SECTION'],
                ];
            }
        }
        $destination['groups'] = $groups;
        $destination['honor'] = count($qualified);
        $destination['regular'] = count($regular);
        $plan['summary']['honor'] += count($qualified);
        $plan['summary']['regular'] += count($regular);
        $plan['summary']['promoted'] += count($ids);
        unset($destination['ids']);
    }
    unset($destination);

    // Incomplete academic records block execution; they can never be inferred as passing.
    $plan['blocked'] = !$plan['students'] || $plan['academic_incomplete'];
    // The fingerprint protects the reviewed academic/placement snapshot.
    // Administrator choices are submitted with the final confirmation and
    // validated again by the runner, so changing a Grade 10 strand choice in
    // the open review must not invalidate an otherwise current preview.
    $plan['fingerprint'] = hash('sha256', json_encode([$context, $targets, $sectioningSeed], JSON_THROW_ON_ERROR));
    return $plan;
}
