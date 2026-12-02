<?php
require_once __DIR__ . '/promotion-planner.php';
require_once __DIR__ . '/teacher-access-schema.php';
require_once __DIR__ . '/student-status-schema.php';
require_once __DIR__ . '/student-honor-schema.php';
require_once __DIR__ . '/graduation-eligibility.php';

function promotionPlacementState(array $student): array
{
    $state = [];
    foreach (['GRADE','STRAND','SECTION','ENROLLMENT_STATUS','STUDENT_STATUS','ARCHIVE_REASON','IS_ARCHIVED','ARCHIVED_AT','ARCHIVED_BY'] as $field) {
        $state[$field] = ($student[$field] ?? null) === null ? null : (string) $student[$field];
    }
    return $state;
}

/** All validation, new sections, history and changes share one transaction. */
function executePromotionRollover(mysqli $conn, string $year, array $targets, array $choices, string $previewHash, string $administrator): array
{
    ensurePromotionPolicySchema($conn);
    ensureStudentHonorSchema($conn);
    $conn->begin_transaction();
    try {
        $context = promotionContext($conn,$year,true);
        $choices['require_grade10_strands'] = true;
        $plan = buildPromotionPlan($context,$targets,$choices);
        if ($plan['blocked']) {
            if (!empty($plan['academic_incomplete'])) {
                throw new RuntimeException('Rollover blocked: complete and review all required academic records first.');
            }
            throw new RuntimeException('Rollover blocked: no enrolled students are available for promotion.');
        }
        if ($previewHash === '' || !hash_equals($plan['fingerprint'],$previewHash)) throw new RuntimeException('Grades, placement settings, students or targets changed. Refresh and review the preview before confirming.');
        $parts = explode('-',$year); $nextYear = ((int)$parts[0]+1).'-'.((int)$parts[1]+1);
        $run = $conn->prepare('INSERT INTO school_year_rollover_runs (SOURCE_YEAR,TARGET_YEAR,PREVIEW_HASH) VALUES (?,?,?)');
        $run->bind_param('sss',$year,$nextYear,$previewHash); $run->execute(); $runId = (int)$conn->insert_id;
        $insertSection = $conn->prepare("INSERT INTO sections (SECTION,GRADE,STRAND,BASE_SECTION,IS_ACTIVE,CAPACITY,SORT_ORDER) VALUES (?,?,?,'',1,?,?)");
        $track = $conn->prepare('INSERT INTO school_year_rollover_sections (SCHOOL_YEAR,SECTION,GRADE,STRAND,RUN_ID) VALUES (?,?,?,?,?)');
        $created = 0;
        $sectionDestinations = array_merge(
            array_values($plan['destinations']),
            array_values($plan['retained_destinations'] ?? []),
        );
        foreach ($sectionDestinations as $destination) foreach ($destination['groups'] as $group) {
            $section = $group['section'];
            if (empty($section['VIRTUAL'])) continue;
            $insertSection->bind_param('sisii',$section['SECTION'],$section['GRADE'],$section['STRAND'],$section['CAPACITY'],$section['SORT_ORDER']); $insertSection->execute();
            $track->bind_param('ssisi',$year,$section['SECTION'],$section['GRADE'],$section['STRAND'],$runId); $track->execute(); $created++;
        }
        if (!empty($choices['honor_sections']) && is_array($choices['honor_sections'])) {
            $findHonorSection = $conn->prepare('SELECT SECTION_ID FROM sections WHERE SECTION=? AND GRADE=? AND STRAND=? LIMIT 1');
            $previousHonor = $conn->prepare('SELECT SECTION_ID FROM promotion_honor_sections WHERE GRADE=? AND STRAND=? FOR UPDATE');
            $saveHonorSnapshot = $conn->prepare('INSERT INTO school_year_rollover_honor_sections (RUN_ID,GRADE,STRAND,PREVIOUS_SECTION_ID,APPLIED_SECTION_ID) VALUES (?,?,?,?,?)');
            $saveHonor = $conn->prepare('INSERT INTO promotion_honor_sections (GRADE,STRAND,SECTION_ID) VALUES (?,?,?) ON DUPLICATE KEY UPDATE SECTION_ID=VALUES(SECTION_ID)');
            $conflictHonor = $conn->prepare('SELECT COUNT(*) total FROM promotion_honor_sections WHERE SECTION_ID=? AND NOT (GRADE=? AND STRAND=?)');
            foreach ($choices['honor_sections'] as $destinationKey => $requestedSectionId) {
                if (!isset($plan['destinations'][$destinationKey])) continue;
                $destination = $plan['destinations'][$destinationKey];
                $honorSection = $destination['honor_section'] ?? [];
                $sectionId = (int) ($honorSection['SECTION_ID'] ?? 0);
                if ($sectionId <= 0) {
                    $sectionName = (string) ($honorSection['SECTION'] ?? '');
                    $sectionGrade = (int) $destination['grade'];
                    $sectionStrand = (string) $destination['strand'];
                    $findHonorSection->bind_param('sis', $sectionName, $sectionGrade, $sectionStrand);
                    $findHonorSection->execute();
                    $sectionId = (int) ($findHonorSection->get_result()->fetch_assoc()['SECTION_ID'] ?? 0);
                }
                if ($sectionId <= 0 || $sectionId !== (int) $requestedSectionId) throw new RuntimeException('The selected honor section changed. Refresh the rollover review.');
                $grade = (int) $destination['grade']; $strand = (string) $destination['strand'];
                $conflictHonor->bind_param('iis', $sectionId, $grade, $strand); $conflictHonor->execute();
                if ((int) ($conflictHonor->get_result()->fetch_assoc()['total'] ?? 0) > 0) throw new RuntimeException('The selected section is already configured for another honor group.');
                $previousHonor->bind_param('is', $grade, $strand); $previousHonor->execute();
                $previousRow = $previousHonor->get_result()->fetch_assoc();
                $previousSectionId = $previousRow === null ? null : (int) $previousRow['SECTION_ID'];
                $saveHonorSnapshot->bind_param('iisii', $runId, $grade, $strand, $previousSectionId, $sectionId);
                $saveHonorSnapshot->execute();
                $saveHonor->bind_param('isi', $grade, $strand, $sectionId); $saveHonor->execute();
            }
        }
        // Only fill missing active-year snapshots; older attendance is never rewritten.
        $start = $parts[0].'-06-01'; $end = $parts[1].'-06-01';
        $attendance = $conn->prepare("UPDATE attendance a JOIN students s ON TRIM(s.STUDENT_ID)=TRIM(a.STUDENT_ID)
            SET a.GRADE_SNAPSHOT=COALESCE(a.GRADE_SNAPSHOT,s.GRADE),a.STRAND_SNAPSHOT=IF(a.STRAND_SNAPSHOT='',s.STRAND,a.STRAND_SNAPSHOT),a.SECTION_SNAPSHOT=IF(a.SECTION_SNAPSHOT='',s.SECTION,a.SECTION_SNAPSHOT)
            WHERE a.TIME_IN>=? AND a.TIME_IN<? AND (a.SECTION_SNAPSHOT='' OR a.SECTION_SNAPSHOT IS NULL)");
        $attendance->bind_param('ss',$start,$end); $attendance->execute();
        $history = $conn->prepare('INSERT IGNORE INTO student_school_history (STUDENT_ID,SCHOOL_YEAR,GRADE,STRAND,SECTION,ENROLLMENT_STATUS) VALUES (?,?,?,?,?,?)');
        $decision = $conn->prepare('INSERT INTO student_promotion_decisions (STUDENT_ID,SCHOOL_YEAR,FAILED_SUBJECTS,DECISION,IS_RETAINED) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE FAILED_SUBJECTS=VALUES(FAILED_SUBJECTS),DECISION=VALUES(DECISION),IS_RETAINED=VALUES(IS_RETAINED)');
        $update = $conn->prepare('UPDATE students SET GRADE=?,STRAND=?,SECTION=?,ENROLLMENT_STATUS=?,STUDENT_STATUS=?,ARCHIVE_REASON=?,IS_ARCHIVED=?,ARCHIVED_AT=?,ARCHIVED_BY=? WHERE STUDENT_ID=?');
        $snapshot = $conn->prepare('INSERT INTO school_year_rollover_students (RUN_ID,STUDENT_ID,BEFORE_STATE,AFTER_STATE,ACADEMIC_STANDING) VALUES (?,?,?,?,?)');
        $pendingStatusHistory = $conn->prepare('INSERT INTO student_status_history (STUDENT_RECORD_ID,STUDENT_ID,SCHOOL_YEAR,PREVIOUS_STATUS,NEW_STATUS,LEGACY_SOURCE_STATUS,REASON_CATEGORY,EXPLANATION,EFFECTIVE_DATE,INITIATED_BY,APPROVED_BY) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
        foreach ($plan['students'] as $id=>$record) {
            $id = (string)$id; $student=$record['student']; $standing=$record['standing'];
            $before = promotionPlacementState($student); $after = $before;
            $isRetained = $standing['decision'] === 'Retained';
            $isPendingStrand = $standing['decision'] === 'Pending strand selection';
            $isGraduate = false;
            if ((int) $student['GRADE'] === 12 && !$isRetained) {
                $eligibility = studentGraduationEligibility($conn, $id);
                if ($eligibility['eligible'] && validGraduationApproval($conn, $id, $year, (string)$eligibility['fingerprint'])) {
                    $isGraduate = true;
                } else {
                    $standing['decision'] = 'Graduation pending';
                    $standing['graduation_blockers'] = $eligibility['blockers'];
                    $plan['summary']['graduated'] = max(0, (int)$plan['summary']['graduated'] - 1);
                    $plan['summary']['retained']++;
                }
            }
            if ($isPendingStrand) {
                // Passing Grade 10 learners continue as Grade 11 students,
                // but cannot be put in a strand or advisory section until the
                // learner's choice has been recorded by an administrator.
                $after['GRADE'] = '11';
                $after['STRAND'] = '';
                $after['SECTION'] = '';
                $after['ENROLLMENT_STATUS'] = 'Enrolled';
                $after['STUDENT_STATUS'] = 'Pending';
                $after['ARCHIVE_REASON'] = '';
                $after['IS_ARCHIVED'] = '0';
                $after['ARCHIVED_AT'] = null;
                $after['ARCHIVED_BY'] = null;
            } elseif ($record['placement']) {
                foreach ($record['placement'] as $field=>$value) $after[$field]=(string)$value;
                $after['STUDENT_STATUS'] = 'Active';
            } elseif ($isGraduate) {
                // Grade 12 closes out for both Academic and Techpro. The
                // enrollment marker records graduation while the profile is
                // removed from every active roster via STUDENT_STATUS/is_archived.
                $after['ENROLLMENT_STATUS']='Graduated';
                $after['STUDENT_STATUS']='Archived';
                $after['ARCHIVE_REASON']='Graduated';
                $after['IS_ARCHIVED']='1';
                $after['ARCHIVED_AT']=date('Y-m-d H:i:s');
                $after['ARCHIVED_BY']=$administrator;
            }
            $historyStatus = $isGraduate ? 'Graduated' : (string) $student['ENROLLMENT_STATUS'];
            $history->bind_param('ssisss',$id,$year,$student['GRADE'],$student['STRAND'],$student['SECTION'],$historyStatus); $history->execute();
            $decisionValue = $isGraduate ? 'Graduated' : $standing['decision'];
            $retainedFlag = $isRetained ? 1 : 0;
            $decision->bind_param('ssisi',$id,$year,$standing['failed'],$decisionValue,$retainedFlag); $decision->execute();
            if ($after !== $before) {
                $update->bind_param('isssssisss',$after['GRADE'],$after['STRAND'],$after['SECTION'],$after['ENROLLMENT_STATUS'],$after['STUDENT_STATUS'],$after['ARCHIVE_REASON'],$after['IS_ARCHIVED'],$after['ARCHIVED_AT'],$after['ARCHIVED_BY'],$id); $update->execute();
            }
            if ($isPendingStrand) {
                $recordId = (int) ($student['ID'] ?? 0);
                $previousStatus = (string) ($student['STUDENT_STATUS'] ?? 'Active');
                $newStatus = 'Pending';
                $legacy = '';
                $category = 'Grade 11 strand selection';
                $explanation = 'Promoted from Grade 10; Grade 11 strand and section remain unassigned pending the learner\'s choice.';
                $effectiveDate = date('Y-m-d');
                $pendingStatusHistory->bind_param('issssssssss', $recordId, $id, $nextYear, $previousStatus, $newStatus, $legacy, $category, $explanation, $effectiveDate, $administrator, $administrator);
                $pendingStatusHistory->execute();
            }
            $beforeJson=json_encode($before,JSON_THROW_ON_ERROR); $afterJson=json_encode($after,JSON_THROW_ON_ERROR); $academicJson=json_encode($standing,JSON_THROW_ON_ERROR);
            $snapshot->bind_param('issss',$runId,$id,$beforeJson,$afterJson,$academicJson); $snapshot->execute();
        }
        foreach ($plan['archives'] as $id => $record) {
            $id = (string) $id; $student = $record['student']; $reason = $record['reason'];
            $before = promotionPlacementState($student); $after = $before;
            $after['ENROLLMENT_STATUS'] = $reason;
            $after['STUDENT_STATUS'] = 'Archived';
            $after['ARCHIVE_REASON'] = (string) ($archive['archive_reason'] ?? $reason);
            $after['IS_ARCHIVED'] = '1';
            $after['ARCHIVED_AT'] = date('Y-m-d H:i:s');
            $after['ARCHIVED_BY'] = $administrator;
            $history->bind_param('ssisss',$id,$year,$student['GRADE'],$student['STRAND'],$student['SECTION'],$reason); $history->execute();
            $decisionValue = $reason;
            $failed = 0;
            $retainedFlag = 0;
            $decision->bind_param('ssisi',$id,$year,$failed,$decisionValue,$retainedFlag); $decision->execute();
            $update->bind_param('isssssisss',$after['GRADE'],$after['STRAND'],$after['SECTION'],$after['ENROLLMENT_STATUS'],$after['STUDENT_STATUS'],$after['ARCHIVE_REASON'],$after['IS_ARCHIVED'],$after['ARCHIVED_AT'],$after['ARCHIVED_BY'],$id); $update->execute();
            $beforeJson=json_encode($before,JSON_THROW_ON_ERROR); $afterJson=json_encode($after,JSON_THROW_ON_ERROR);
            $academicJson=json_encode(['decision'=>$reason,'archived'=>true],JSON_THROW_ON_ERROR);
            $snapshot->bind_param('issss',$runId,$id,$beforeJson,$afterJson,$academicJson); $snapshot->execute();
        }
        carryForwardTeacherAssignments($conn,$year,$nextYear);
        $activate=$conn->prepare('UPDATE school_year_settings SET ACTIVE_SCHOOL_YEAR=? WHERE ID=1');
        $activate->bind_param('s',$nextYear); $activate->execute();
        $conn->commit();
        return ['run'=>$runId,'next_year'=>$nextYear,'created'=>$created,'summary'=>$plan['summary']];
    } catch (Throwable $error) { $conn->rollback(); throw $error; }
}

/** Immutable per-run snapshots make undo and undo/re-run safe. Caller owns transaction. */
function undoPromotionRun(mysqli $conn, array $run): int
{
    $stmt=$conn->prepare('SELECT * FROM school_year_rollover_students WHERE RUN_ID=? ORDER BY STUDENT_ID');
    $stmt->bind_param('i',$run['ID']); $stmt->execute(); $snapshots=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $find=$conn->prepare('SELECT * FROM students WHERE STUDENT_ID=? FOR UPDATE');
    $restore=$conn->prepare('UPDATE students SET GRADE=?,STRAND=?,SECTION=?,ENROLLMENT_STATUS=?,STUDENT_STATUS=?,ARCHIVE_REASON=?,IS_ARCHIVED=?,ARCHIVED_AT=?,ARCHIVED_BY=? WHERE STUDENT_ID=?');
    $studentIds = [];
    foreach ($snapshots as $snapshot) {
        $id=$snapshot['STUDENT_ID']; $find->bind_param('s',$id); $find->execute(); $student=$find->get_result()->fetch_assoc();
        $expectedAfter=json_decode($snapshot['AFTER_STATE'],true,512,JSON_THROW_ON_ERROR);
        $current= promotionPlacementState($student ?: []);
        // Compare only the fields captured by this run. Older audit snapshots
        // predate STUDENT_STATUS and must still be undoable.
        foreach ($expectedAfter as $field=>$value) {
            if (!$student || ($current[$field] ?? null) !== $value) throw new RuntimeException('A student placement changed after rollover. Review those changes before undoing.');
        }
        $state=json_decode($snapshot['BEFORE_STATE'],true,512,JSON_THROW_ON_ERROR);
        $grade=(string)($state['GRADE'] ?? '');
        $strand=(string)($state['STRAND'] ?? '');
        $section=(string)($state['SECTION'] ?? '');
        $enrollment=(string)($state['ENROLLMENT_STATUS'] ?? 'Enrolled');
        $studentStatus=(string)($state['STUDENT_STATUS'] ?? 'Active');
        $archiveReason=(string)($state['ARCHIVE_REASON'] ?? '');
        $isArchived=(string)($state['IS_ARCHIVED'] ?? '0');
        $archivedAt=$state['ARCHIVED_AT'] ?? null;
        $archivedBy=$state['ARCHIVED_BY'] ?? null;
        $restore->bind_param('isssssisss',$grade,$strand,$section,$enrollment,$studentStatus,$archiveReason,$isArchived,$archivedAt,$archivedBy,$id); $restore->execute();
        $studentIds[] = $id;
    }
    // Retention approval is a source-year rollover decision. Reopening that
    // school year must reopen the request and remove the generated retained
    // flag, otherwise teacher rosters continue to show a stale final outcome.
    if ($studentIds) {
        $sourceYear = (string)$run['SOURCE_YEAR'];
        $resetRequests = $conn->prepare("UPDATE student_retention_requests SET STATUS='Reopened', REVIEWED_BY=NULL, REVIEWED_AT=NULL, FAILED_SUBJECTS_SUMMARY='', REVIEW_NOTES='Rollover undone; retention decision reopened for review.' WHERE SCHOOL_YEAR=? AND STUDENT_ID=? AND STATUS='Approved'");
        $clearFlags = $conn->prepare("DELETE FROM student_promotion_decisions WHERE SCHOOL_YEAR=? AND STUDENT_ID=? AND DECISION='Retained' AND IS_RETAINED=1");
        foreach ($studentIds as $studentId) {
            $resetRequests->bind_param('ss', $sourceYear, $studentId); $resetRequests->execute();
            $clearFlags->bind_param('ss', $sourceYear, $studentId); $clearFlags->execute();
        }
    }
    $honorSections = $conn->prepare('SELECT GRADE,STRAND,PREVIOUS_SECTION_ID,APPLIED_SECTION_ID FROM school_year_rollover_honor_sections WHERE RUN_ID=? ORDER BY GRADE,STRAND');
    $honorSections->bind_param('i', $run['ID']); $honorSections->execute();
    $restoreHonor = $conn->prepare('INSERT INTO promotion_honor_sections (GRADE,STRAND,SECTION_ID) VALUES (?,?,?) ON DUPLICATE KEY UPDATE SECTION_ID=VALUES(SECTION_ID)');
    $removeHonor = $conn->prepare('DELETE FROM promotion_honor_sections WHERE GRADE=? AND STRAND=? AND SECTION_ID=?');
    foreach ($honorSections->get_result()->fetch_all(MYSQLI_ASSOC) as $honorSnapshot) {
        $grade = (int) $honorSnapshot['GRADE']; $strand = (string) $honorSnapshot['STRAND'];
        if ($honorSnapshot['PREVIOUS_SECTION_ID'] === null) {
            $appliedSectionId = (int) $honorSnapshot['APPLIED_SECTION_ID'];
            $removeHonor->bind_param('isi', $grade, $strand, $appliedSectionId); $removeHonor->execute();
        } else {
            $previousSectionId = (int) $honorSnapshot['PREVIOUS_SECTION_ID'];
            $restoreHonor->bind_param('isi', $grade, $strand, $previousSectionId); $restoreHonor->execute();
        }
    }
    $mark=$conn->prepare('UPDATE school_year_rollover_runs SET UNDONE_AT=NOW() WHERE ID=?');
    $mark->bind_param('i',$run['ID']); $mark->execute();
    return count($snapshots);
}

/**
 * Remove empty virtual sections made by an undone rollover, without letting a
 * foreign-key reference prevent the student rollback. The caller owns the
 * transaction and invokes this only after student placements are restored.
 *
 * @return array{deleted:int,deactivated:int,retained:int}
 */
function cleanupUndoneRolloverSections(mysqli $conn, ?int $runId, string $sourceYear): array
{
    $sections = $conn->prepare(
        "SELECT s.SECTION_ID, s.SECTION
           FROM school_year_rollover_sections r
           JOIN sections s ON s.SECTION=r.SECTION
                         AND s.GRADE=r.GRADE
                         AND s.STRAND=r.STRAND
          WHERE s.BASE_SECTION=''
            AND (r.RUN_ID=? OR (r.RUN_ID IS NULL AND r.SCHOOL_YEAR=?))
          FOR UPDATE",
    );
    $sections->bind_param('is', $runId, $sourceYear);
    $sections->execute();
    $trackedSections = $sections->get_result()->fetch_all(MYSQLI_ASSOC);

    $enrolled = $conn->prepare(
        "SELECT COUNT(*) total FROM students
          WHERE SECTION=? AND ENROLLMENT_STATUS='Enrolled' AND COALESCE(IS_ARCHIVED,0)=0",
    );
    $delete = $conn->prepare("DELETE FROM sections WHERE SECTION_ID=? AND BASE_SECTION=''");
    $deactivate = $conn->prepare("UPDATE sections SET IS_ACTIVE=0 WHERE SECTION_ID=? AND BASE_SECTION=''");
    $result = ['deleted'=>0, 'deactivated'=>0, 'retained'=>0];

    foreach ($trackedSections as $section) {
        $sectionId = (int) $section['SECTION_ID'];
        $sectionName = (string) $section['SECTION'];
        $enrolled->bind_param('s', $sectionName);
        $enrolled->execute();
        if ((int) ($enrolled->get_result()->fetch_assoc()['total'] ?? 0) > 0) {
            $result['retained']++;
            continue;
        }

        try {
            $delete->bind_param('i', $sectionId);
            $delete->execute();
            if ($delete->affected_rows > 0) $result['deleted']++;
        } catch (mysqli_sql_exception $exception) {
            // A historical foreign-key reference must survive; hide the empty
            // virtual section instead of failing an otherwise valid undo.
            if ((int) $exception->getCode() !== 1451) throw $exception;
            $deactivate->bind_param('i', $sectionId);
            $deactivate->execute();
            if ($deactivate->affected_rows > 0) $result['deactivated']++;
        }
    }

    $removeTracking = $conn->prepare(
        "DELETE FROM school_year_rollover_sections
          WHERE RUN_ID=? OR (RUN_ID IS NULL AND SCHOOL_YEAR=?)",
    );
    $removeTracking->bind_param('is', $runId, $sourceYear);
    $removeTracking->execute();
    $conn->query('DELETE FROM school_year_promotion_plan');
    return $result;
}
