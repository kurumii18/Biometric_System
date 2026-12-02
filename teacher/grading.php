<?php
require "page-guard.php";
$_SESSION['toast'] = ['message' => 'Teacher grade entry is no longer used. Submit a retention request with a documented reason from Students when needed.', 'type' => 'info'];
header('Location: students.php');
exit;
require_once "../config/db_conn.php";
require_once "../includes/student-profile-schema.php";
require_once "../includes/attendance-schema.php";
require_once "../includes/teacher-profile-schema.php";
require_once "../includes/teacher-assignment-schema.php";
require_once "../includes/school-year-schema.php";
require "../includes/student-promotion-schema.php";
require "../includes/csrf-token.php";
ensureStudentProfileColumns($conn);
ensureAttendanceTimeOutColumn($conn);
ensureTeacherProfileColumns($conn);
ensureTeacherAssignmentSchema($conn);
ensureSchoolYearRolloverSchema($conn);
ensureStudentPromotionSchema($conn);
require "components.php";

$teacherId = (int) ($_SESSION["teacher-id"] ?? 0);
$assignments = teacherAssignments($conn, $teacherId);
if (!$assignments) {
    teacherHead('Grading'); teacherShell('Grading');
    echo '<div class="mb-6 flex flex-wrap justify-between gap-3"><h2 class="text-2xl font-black">Grading</h2><a href="students.php" class="btn btn-secondary">Back to Students</a></div><section class="card p-5"><p class="font-bold">No grading class is available for this school year.</p><p class="mt-2 text-sm text-slate-500">Ask the administrator to verify your advisory section and grading access.</p></section>';
    teacherFoot(); exit;
}

$grades = [];
foreach ($assignments as $assignment) {
    $assignedGrade = (int) $assignment["GRADE"];
    if (!in_array($assignedGrade, $grades, true)) {
        $grades[] = $assignedGrade;
    }
}
sort($grades);

$default = $assignments[0];
$grade = (int) ($_GET["grade"] ?? $default["GRADE"]);
if (!in_array($grade, $grades, true)) {
    $_SESSION['toast'] = [
        'message' => 'That grade is not assigned to your account. Showing your assigned class instead.',
        'type' => 'error',
    ];
    header('Location: grading.php?' . http_build_query([
        'grade' => (int) $default['GRADE'],
        'section' => $default['SECTION'],
    ]));
    exit;
}

$sectionResult = $conn->prepare(
    "SELECT ta.GRADE, ta.SECTION, COUNT(DISTINCT s.ID) student_count, MAX(ta.STRAND) STRAND FROM current_teacher_advisory_assignments ta LEFT JOIN students s ON s.GRADE = ta.GRADE AND s.SECTION = ta.SECTION AND s.STRAND=ta.STRAND AND s.ENROLLMENT_STATUS='Enrolled' AND COALESCE(s.IS_ARCHIVED,0)=0 WHERE ta.TEACHER_ID = ? GROUP BY ta.GRADE, ta.SECTION ORDER BY ta.GRADE, ta.SECTION",
);
$sectionResult->bind_param("i", $teacherId);
$sectionResult->execute();
$allSections = [];
$sectionRows = $sectionResult->get_result();
while ($item = $sectionRows->fetch_assoc()) {
    $allSections[] = $item;
}
// The grade pills filter the section cards client-side, so every assigned
// section is rendered and only the active grade's cards are visible initially.
$sections = array_values(array_filter(
    $allSections,
    fn(array $item): bool => (int) $item['GRADE'] === $grade,
));

$section = trim($_GET["section"] ?? "");
$sectionExists = false;
$sectionRow = null;
foreach ($sections as $item) {
    if ($item["SECTION"] === $section) {
        $sectionExists = true;
        $sectionRow = $item;
        break;
    }
}
if (!$sectionExists) {
    $section = $sections[0]["SECTION"] ?? "";
    $sectionRow = $sections[0] ?? null;
}

$assignedSubject = 'Advisory grade record';
$assignedStrand = trim((string) ($sectionRow["STRAND"] ?? ""));
$schoolYear = (string) (($conn->query('SELECT ACTIVE_SCHOOL_YEAR FROM school_year_settings WHERE ID=1')->fetch_assoc())['ACTIVE_SCHOOL_YEAR'] ?? '');
if ($grade >= 11) {
    header('Location: shs-grading.php?' . http_build_query(['grade' => $grade, 'section' => $section]));
    exit;
}
// Junior High now follows the same three-term gradebook pattern as SHS. The
// former Q1--Q4 screen and its records remain available as historical data;
// new entries are stored in the separate JHS term tables.
if ($grade >= 7 && $grade <= 10) {
    header('Location: jhs-grading.php?' . http_build_query(['grade' => $grade, 'section' => $section]));
    exit;
}
$setting = $conn->query('SELECT ACTIVE_SCHOOL_YEAR FROM school_year_settings WHERE ID=1')->fetch_assoc();
$schoolYear = (string) ($setting['ACTIVE_SCHOOL_YEAR'] ?? '');

$month = (int) date("n");
$defaultQuarter = $month >= 6 && $month <= 8 ? 1 : ($month >= 9 && $month <= 11 ? 2 : (($month === 12 || $month <= 2) ? 3 : 4));
$activeQuarter = (int) ($_GET["quarter"] ?? $defaultQuarter);
if ($activeQuarter < 1 || $activeQuarter > 4) {
    $activeQuarter = $defaultQuarter;
}

$today = date("Y-m-d");
$stmt = $conn->prepare(
    "SELECT s.*, (SELECT COUNT(*) FROM attendance a WHERE TRIM(a.STUDENT_ID) = TRIM(s.STUDENT_ID) AND DATE(a.TIME_IN) = ?) attended_today, (SELECT a.ATTENDANCE_REMARK FROM attendance a WHERE TRIM(a.STUDENT_ID) = TRIM(s.STUDENT_ID) AND DATE(a.TIME_IN) = ? ORDER BY a.ID DESC LIMIT 1) attendance_remark FROM students s WHERE s.SECTION = ? AND s.GRADE = ? AND s.STRAND=? AND s.ENROLLMENT_STATUS='Enrolled' AND COALESCE(s.IS_ARCHIVED,0)=0 ORDER BY s.LAST_NAME, s.FIRST_NAME, s.STUDENT_NAME",
);
$stmt->bind_param("sssis", $today, $today, $section, $grade, $assignedStrand);
$stmt->execute();
$studentRows = $stmt->get_result();
$students = [];
while ($student = $studentRows->fetch_assoc()) {
    $students[] = $student;
}

// The roster shows a read-only overall average. Quarter marks are entered in
// the student grade sheet, not directly in this table.
$studentAverages = [];
if ($students) {
    $averageStmt = $conn->prepare(
        "SELECT ssr.STUDENT_ID,COUNT(DISTINCT ssr.SUBJECT) subject_count,
                SUM(CASE WHEN ssr.Q1_GRADE IS NULL THEN 1 ELSE 0 END) q1_incomplete,
                SUM(CASE WHEN ssr.Q2_GRADE IS NULL THEN 1 ELSE 0 END) q2_incomplete,
                SUM(CASE WHEN ssr.Q3_GRADE IS NULL THEN 1 ELSE 0 END) q3_incomplete,
                SUM(CASE WHEN ssr.Q4_GRADE IS NULL THEN 1 ELSE 0 END) q4_incomplete,
                SUM(CASE WHEN ssr.FINAL_GRADE IS NULL THEN 1 ELSE 0 END) incomplete_subjects,
                AVG(ssr.Q1_GRADE) q1_average,AVG(ssr.Q2_GRADE) q2_average,
                AVG(ssr.Q3_GRADE) q3_average,AVG(ssr.Q4_GRADE) q4_average,
                AVG(ssr.FINAL_GRADE) overall_average
           FROM student_subject_results ssr
           JOIN students s ON TRIM(s.STUDENT_ID)=TRIM(ssr.STUDENT_ID)
          WHERE s.GRADE=? AND s.SECTION=? AND s.ENROLLMENT_STATUS='Enrolled' AND COALESCE(s.IS_ARCHIVED,0)=0 AND ssr.SCHOOL_YEAR=?
          GROUP BY ssr.STUDENT_ID",
    );
    $averageStmt->bind_param('iss', $grade, $section, $schoolYear);
    $averageStmt->execute();
    $averageRows = $averageStmt->get_result();
    while ($averageRow = $averageRows->fetch_assoc()) {
        $studentAverages[trim((string) $averageRow['STUDENT_ID'])] = $averageRow;
    }
}

$displayStudentName = function (array $student): string {
    return trim(
        ($student["LAST_NAME"] ?? "") .
            ", " .
            ($student["FIRST_NAME"] ?? "") .
            (!empty($student["MIDDLE_NAME"]) ? ", " . $student["MIDDLE_NAME"] : ""),
        ", ",
    ) ?: ($student["STUDENT_NAME"] ?? "");
};
$displayGradeValue = function ($value): string {
    if ($value === null || $value === '') {
        return '';
    }
    return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
};

$gradeItems = [];
foreach ($grades as $assignedGrade) {
    $gradeItems[] = [
        'value' => (string) $assignedGrade,
        // Grades 11 and 12 are labelled as SHS so the selector matches the
        // language used by the school even when both levels are assigned.
        'label' => $assignedGrade >= 11 ? 'SHS ' . $assignedGrade : 'Grade ' . $assignedGrade,
    ];
}
teacherHead("Grading");
teacherShell("Grading");
?>
<style>
    #quarterly-grades [data-quarter].is-active-quarter {
        background-color: rgb(219 234 254 / .65);
        box-shadow: inset 0 -2px 0 #2563eb;
    }

    html[data-theme="dark"] #quarterly-grades [data-quarter].is-active-quarter {
        background-color: rgb(30 64 175 / .28);
        box-shadow: inset 0 -2px 0 #60a5fa;
    }

    #quarterly-grades input[type="number"]::-webkit-outer-spin-button,
    #quarterly-grades input[type="number"]::-webkit-inner-spin-button {
        margin: 0;
        -webkit-appearance: none;
    }

    #quarterly-grades input[type="number"] {
        -moz-appearance: textfield;
    }

    #quarterly-grades [data-quarter-input][readonly] {
        background: transparent;
        border-color: transparent;
        color: inherit;
        font-weight: 500;
        cursor: default;
    }

    #quarterly-grades [data-quarter-input]:focus-visible {
        outline: 2px solid #3b82f6;
        outline-offset: 2px;
    }

    #quarterly-grades [data-grade-row][data-dirty] td:first-child {
        box-shadow: inset 3px 0 0 #f59e0b;
    }

    #quarterly-grades[data-readonly="true"] [data-quarter] > span {
        display: none;
    }
</style>
<div class="mb-6 flex flex-wrap items-center justify-between gap-3"><h2 class="text-2xl font-black text-slate-900 dark:text-white">Grading</h2><a href="students.php" class="btn btn-secondary">Back to Students</a></div>
<section class="mb-6 w-full overflow-hidden rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-800 dark:bg-slate-900">
    <div class="flex w-full flex-col gap-4 border-b border-slate-100 pb-5 dark:border-slate-800 xl:flex-row xl:items-center xl:justify-between">
        <div class="min-w-0">
            <p class="text-xs font-bold uppercase tracking-wider text-slate-400">Grade level</p>
            <p class="mt-1 text-sm font-semibold text-slate-500 dark:text-slate-400">Choose a grade to filter the
                section cards, then open a section to review its quarterly grades.</p>
        </div>
        <div class="-mx-1 max-w-full overflow-x-auto px-1 pb-1">
            <?= ui_capsule_group('grade_filter', $gradeItems, (string) $grade, [
                'aria_label' => 'Assigned grades',
                'hidden_input' => true,
                'container_class' => 'inline-flex items-center gap-1 rounded-full border border-slate-200 bg-white p-1.5 shadow-sm dark:border-slate-800 dark:bg-slate-900/90',
            ]) ?>
        </div>
    </div>

    <div class="mt-5 flex w-full flex-wrap items-center justify-between gap-2">
        <p class="text-xs font-bold uppercase tracking-wider text-slate-400">Current sections</p>
        <p id="section-count-label" aria-live="polite" class="text-xs font-semibold text-slate-400"><?= count($sections) ?>
            section<?= count($sections) === 1 ? '' : 's' ?> assigned</p>
    </div>
    <div class="mt-3 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4 w-full">
        <?php foreach ($allSections as $item):
            $cardGrade = (int) $item['GRADE'];
            $isActive = $cardGrade === $grade && $item['SECTION'] === $section;
            $detail = implode(' · ', array_filter([
                trim((string) ($item['STRAND'] ?? '')),
            ], fn($value) => $value !== ''));
            $studentCount = (int) $item['student_count'];
            $cardHref = 'grading.php?' . http_build_query([
                'grade' => $cardGrade,
                'section' => $item['SECTION'],
            ]);
        ?>
        <a href="<?= htmlspecialchars($cardHref) ?>" data-section-card data-section-grade="<?= $cardGrade ?>"
            <?= $cardGrade !== $grade ? 'hidden' : '' ?> <?= $isActive ? 'aria-current="page"' : '' ?>
            class="<?= $isActive
                ? 'rounded-2xl border-2 border-blue-500 bg-blue-600/10 p-5 shadow-sm transition-all cursor-pointer'
                : 'rounded-2xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 p-5 hover:border-slate-400 dark:hover:border-slate-700 transition-all cursor-pointer' ?>">
            <div class="flex items-start justify-between gap-3">
                <div class="min-w-0">
                    <span class="block truncate text-base font-black text-slate-900 dark:text-white"><?= htmlspecialchars($item['SECTION']) ?></span>
                    <?php if ($detail !== ''): ?>
                    <span class="mt-1 block truncate text-xs font-semibold text-slate-500 dark:text-slate-400"><?= htmlspecialchars($detail) ?></span>
                    <?php endif; ?>
                </div>
                <span class="shrink-0 whitespace-nowrap px-2.5 py-1 text-xs font-bold rounded-full bg-slate-800 text-slate-300"><?= $studentCount ?>
                    student<?= $studentCount === 1 ? '' : 's' ?></span>
            </div>
        </a>
        <?php endforeach; ?>
        <?php if (!$sections): ?>
        <div class="col-span-full flex w-full flex-col items-center justify-center rounded-2xl border border-dashed border-slate-300 bg-slate-50 px-6 py-12 text-center dark:border-slate-700 dark:bg-slate-900/60">
            <span class="grid h-12 w-12 place-items-center rounded-2xl bg-white text-slate-400 shadow-sm dark:bg-slate-800">
                <?= icon('briefcase', 'h-6 w-6') ?>
            </span>
            <p class="mt-4 text-base font-bold text-slate-800 dark:text-slate-200">No assigned sections yet</p>
            <p class="mt-1 text-xs text-slate-500">Ask the administrator to assign a class to your account.</p>
        </div>
        <?php endif; ?>
    </div>
</section>

<div class="mb-6"><label for="student-search" class="sr-only">Search students</label><input id="student-search" placeholder="Search by name or LRN" class="w-full rounded-xl border border-slate-300 bg-white px-4 py-3 dark:border-slate-700 dark:bg-slate-900"></div>
<?php if ($students): ?>
<section id="quarterly-grades" data-readonly="true"
    class="mt-6 w-full overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-900">
    <form action="save-subject-result.php" method="post" class="w-full">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="grade" value="<?= $grade ?>">
        <input type="hidden" name="section" value="<?= htmlspecialchars($section) ?>">
        <input type="hidden" name="subject" value="<?= htmlspecialchars($assignedSubject) ?>">
        <?php foreach ($students as $student): ?>
        <input type="hidden" name="student_ids[]" value="<?= (int) $student['ID'] ?>">
        <?php endforeach; ?>

        <div class="flex w-full flex-col gap-4 border-b border-slate-200 p-5 dark:border-slate-800">
            <div class="min-w-0">
                <h3 class="text-xl font-black text-slate-900 dark:text-white">Student averages</h3>
                <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
                    <?= htmlspecialchars($assignedSubject !== '' ? 'Advisory grade record' : 'No grading record assigned') ?>
                    &middot; SY <?= htmlspecialchars($schoolYear !== '' ? $schoolYear : '—') ?>
                    &middot; Grade <?= $grade ?> | <?= htmlspecialchars($section) ?>
                </p>
            </div>
        </div>

        <?php if ($assignedSubject === ''): ?>
        <div class="flex w-full flex-col items-center justify-center px-6 py-14 text-center">
            <p class="text-base font-bold text-slate-800 dark:text-slate-200">No grading record is available for this section</p>
            <p class="mt-1 max-w-md text-xs text-slate-500">Ask the administrator to verify the advisory class setup before quarterly grades are recorded.</p>
        </div>
        <?php else: ?>
        <p class="px-5 py-3 text-xs text-slate-500 dark:text-slate-400">This roster is read-only. Double-click a student row, or focus it and press Enter, to open the grade sheet and enter subject grades.</p>
        <div class="w-full overflow-hidden">
            <table class="w-full table-fixed text-left text-sm">
                <thead class="bg-slate-50 text-xs uppercase tracking-wider text-slate-500 dark:bg-slate-900/60 dark:text-slate-400">
                    <tr>
                        <th class="w-[34%] px-3 py-4 lg:px-5">Student</th>
                        <th class="w-[12%] px-3 py-4 lg:px-5">LRN</th>
                        <?php foreach ([1 => 'Q1', 2 => 'Q2', 3 => 'Q3', 4 => 'Q4'] as $quarterValue => $quarterLabel): ?>
                        <th class="w-[8%] whitespace-nowrap px-1 py-4 text-center"><?= $quarterLabel ?></th>
                        <?php endforeach; ?>
                        <th class="w-[11%] px-2 py-4 text-center">Overall average</th>
                        <th class="w-[11%] px-2 py-4 text-center">Remark</th>
                    </tr>
                </thead>
                <tbody id="student-rows" data-page-size="15" class="divide-y divide-slate-100 dark:divide-slate-800">
                    <?php foreach ($students as $student):
                        $displayName = $displayStudentName($student);
                        $studentKey = trim((string) $student['STUDENT_ID']);
                        $averageRecord = $studentAverages[$studentKey] ?? [];
                        $completeRecord = (int) ($averageRecord['subject_count'] ?? 0) >= 8
                            && (int) ($averageRecord['incomplete_subjects'] ?? 0) === 0;
                        $quarterAverages = [];
                        foreach ([1, 2, 3, 4] as $quarterValue) {
                            $quarterAverages[$quarterValue] = (int) ($averageRecord['subject_count'] ?? 0) >= 8
                                && (int) ($averageRecord['q' . $quarterValue . '_incomplete'] ?? 0) === 0
                                ? (float) $averageRecord['q' . $quarterValue . '_average']
                                : null;
                        }
                        $overallAverage = $completeRecord ? (float) $averageRecord['overall_average'] : null;
                        $finalGrade = $overallAverage;
                        $remark = $overallAverage === null ? '' : studentResultRemark($overallAverage);
                        $quarters = $quarterAverages;
                    ?>
                    <tr data-grade-row data-student-subjects-trigger data-roster-student-id="<?= (int) $student['ID'] ?>" data-search="<?= htmlspecialchars($displayName . ' ' . $student['STUDENT_ID'], ENT_QUOTES) ?>" data-student-id="<?= (int) $student['ID'] ?>" data-student-name="<?= htmlspecialchars($displayName, ENT_QUOTES) ?>" data-grade="<?= (int) $student['GRADE'] ?>" tabindex="0" role="button" aria-label="Open grade sheet for <?= htmlspecialchars($displayName, ENT_QUOTES) ?>"
                        class="cursor-pointer hover:bg-slate-50 focus:bg-blue-50 focus:outline-none dark:hover:bg-slate-800/40 dark:focus:bg-blue-500/10">
                        <td class="px-3 py-4 lg:px-5">
                            <div class="flex min-w-0 items-center gap-3"><img src="../<?= htmlspecialchars(
              $student["IMAGE_PATH"],
          ) ?>" alt="" class="hidden"><span class="min-w-0 break-words font-bold leading-5 text-slate-900 dark:text-white"><?= htmlspecialchars(
    $displayName,
) ?></span></div>
                        </td>
                        <td class="whitespace-nowrap overflow-hidden text-ellipsis px-3 py-4 text-xs font-semibold tracking-tight text-slate-600 dark:text-slate-400 lg:px-5"><?= htmlspecialchars($student['STUDENT_ID']) ?></td>
                        <?php foreach ([1, 2, 3, 4] as $quarterValue): ?>
                        <td class="whitespace-nowrap px-2 py-3 text-center"
                            data-quarter="<?= $quarterValue ?>">
                            <span class="text-sm font-bold text-slate-800 dark:text-slate-100"><?= $quarterAverages[$quarterValue] === null ? '—' : htmlspecialchars($displayGradeValue($quarterAverages[$quarterValue])) ?></span>
                            <input type="number" name="q<?= $quarterValue ?>[<?= (int) $student['ID'] ?>]"
                                value="<?= htmlspecialchars($displayGradeValue($quarters[$quarterValue])) ?>"
                                min="0" max="100" step="0.01" inputmode="decimal" placeholder="—"
                                aria-label="<?= $quarterValue === $activeQuarter ? 'Active quarter: ' : '' ?>Q<?= $quarterValue ?> grade for <?= htmlspecialchars($displayName) ?>"
                                aria-describedby="grade-encoding-help"
                                readonly tabindex="-1" data-quarter-input
                                class="mx-auto w-14 max-w-full rounded-lg border border-slate-300 bg-slate-50 px-1 py-1.5 text-center text-xs font-bold text-slate-700 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200">
                        </td>
                        <?php endforeach; ?>
                        <td class="whitespace-nowrap px-3 py-4 text-center text-base font-black text-slate-900 dark:text-white" data-final>
                            <?= $finalGrade === null ? '—' : htmlspecialchars($displayGradeValue($finalGrade)) ?></td>
                        <td class="whitespace-nowrap px-3 py-4 text-center" data-remark>
                            <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-bold <?= $remark === 'Passed'
    ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-300'
    : ($remark === 'Failed'
        ? 'bg-rose-50 text-rose-700 dark:bg-rose-500/10 dark:text-rose-300'
        : 'bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400') ?>"><?= $remark !== '' ? htmlspecialchars($remark) : 'Not graded' ?></span>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="hidden flex w-full flex-col gap-3 border-t border-slate-200 p-5 dark:border-slate-800 sm:flex-row sm:items-center sm:justify-between">
            <p class="text-sm text-slate-500 dark:text-slate-400">Final is <span
                    class="font-semibold text-slate-700 dark:text-slate-300">(Q1 + Q2 + Q3 + Q4) ÷ 4</span>. While some
                quarters are blank, the average of the quarters entered so far is shown. A final of 75 or higher is
                marked <span class="font-bold text-emerald-700 dark:text-emerald-400">Passed</span>.</p>
            <button type="submit" class="btn btn-primary bg-blue-600 hover:bg-blue-700">Save All Grades</button>
        </div>
        <?php endif; ?>
    </form>
</section>
<?php endif; ?>

<?php if (!$students): ?><p class="p-5 text-slate-500">No students in this assigned class.</p><?php endif; ?>
<div id="student-subjects-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-950/60 p-4" role="dialog" aria-modal="true" aria-labelledby="student-subjects-title" aria-describedby="student-subjects-copy">
    <form id="student-subjects-form" style="width:min(100%, 30rem);max-height:min(74vh,38rem)" class="overflow-hidden rounded-2xl bg-white p-4 shadow-2xl dark:bg-slate-900 sm:p-5">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="student_id" id="student-subjects-student-id">
        <div class="flex items-start justify-between gap-4">
            <div>
                <h2 id="student-subjects-title" class="text-lg font-black text-slate-900 dark:text-white">Junior High subjects</h2>
                <p id="student-subjects-copy" class="mt-0.5 text-xs text-slate-500 dark:text-slate-400"></p>
            </div>
            <button type="button" data-student-subjects-close class="rounded-lg p-2 text-slate-400 transition hover:bg-slate-100 hover:text-slate-800 dark:hover:bg-slate-800" aria-label="Close">×</button>
        </div>
        <div class="mt-3 flex items-center justify-between gap-3">
            <p id="student-subjects-status" class="text-xs font-semibold text-slate-600 dark:text-slate-300" role="status" aria-live="polite"></p>
            <span id="student-subjects-saved" hidden class="shrink-0 rounded-full bg-emerald-100 px-2.5 py-1 text-xs font-black text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300">✓ Saved</span>
        </div>
        <div id="student-subjects-list" class="mt-3 max-h-[40vh] overflow-y-auto pr-1"></div>
        <div id="student-subjects-actions" class="mt-4 flex flex-wrap justify-end gap-2">
            <button type="button" data-student-subjects-close class="btn btn-secondary">Cancel</button>
            <button id="student-subjects-save-button" type="submit" class="btn btn-primary bg-blue-600 hover:bg-blue-700">Save grades</button>
        </div>
    </form>
</div>
<style>
    #grade-save-progress { display:none; position:fixed; inset:0; z-index:9999; align-items:center; justify-content:center; padding:20px; background:rgb(2 6 23 / .72); }
    #grade-save-progress.is-visible { display:flex; }
    #grade-save-progress .grade-save-modal { width:min(100%,360px); padding:28px; border-radius:20px; text-align:center; background:#fff; box-shadow:0 24px 60px rgb(0 0 0 / .38); }
    #grade-save-progress .grade-save-spinner { width:64px; height:64px; margin:auto; border:5px solid #dbeafe; border-top-color:#2563eb; border-radius:999px; animation:grade-save-spin .75s linear infinite; }
    #grade-save-progress .grade-save-check { display:flex; width:64px; height:64px; margin:auto; align-items:center; justify-content:center; border-radius:999px; background:#d1fae5; color:#059669; font-size:38px; font-weight:900; animation:grade-save-check .42s cubic-bezier(.18,.89,.32,1.28) both; }
    #grade-save-progress #grade-save-progress-title { color:#0f172a !important; }
    #grade-save-progress #grade-save-progress-message { color:#475569 !important; }
    #grade-save-progress .is-hidden { display:none; }
    @keyframes grade-save-spin { to { transform:rotate(360deg); } }
    @keyframes grade-save-check { from { opacity:0; transform:scale(.45) rotate(-18deg); } to { opacity:1; transform:scale(1) rotate(0); } }
</style>
<div id="grade-save-progress" role="status" aria-live="polite" aria-atomic="true">
    <div class="grade-save-modal">
        <div data-grade-save-spinner class="grade-save-spinner"></div>
        <div data-grade-save-check class="grade-save-check is-hidden">✓</div>
        <p id="grade-save-progress-title" class="mt-4 text-lg font-black text-slate-900 dark:text-white">Saving grades…</p>
        <p id="grade-save-progress-message" class="mt-1 text-sm text-slate-500 dark:text-slate-400">Please wait while the academic record is updated.</p>
        <button type="button" data-grade-save-continue class="is-hidden btn btn-primary mt-6">Continue</button>
    </div>
</div>
<script src="../js/capsule-control.js?v=3"></script>
<script src="../js/student-pagination.js?v=13"></script>
<script>
    (() => {
        const modal = document.getElementById('student-subjects-modal');
        const form = document.getElementById('student-subjects-form');
        const title = document.getElementById('student-subjects-title');
        const copy = document.getElementById('student-subjects-copy');
        const list = document.getElementById('student-subjects-list');
        const status = document.getElementById('student-subjects-status');
        const savedConfirmation = document.getElementById('student-subjects-saved');
        const studentId = document.getElementById('student-subjects-student-id');
        const actions = document.getElementById('student-subjects-actions');
        const saveButton = document.getElementById('student-subjects-save-button');
        const saveProgress = document.getElementById('grade-save-progress');
        const saveSpinner = saveProgress?.querySelector('[data-grade-save-spinner]');
        const saveCheck = saveProgress?.querySelector('[data-grade-save-check]');
        const saveContinue = saveProgress?.querySelector('[data-grade-save-continue]');
        const saveProgressTitle = document.getElementById('grade-save-progress-title');
        const saveProgressMessage = document.getElementById('grade-save-progress-message');
        let trigger = null;
        let saving = false;
        const draftKey = () => `student-grade-sheet:${studentId.value}`;
        const closeModal = () => {
            modal?.classList.add('hidden');
            modal?.classList.remove('flex');
            trigger?.focus();
        };
        const showMessage = message => { if (status) status.textContent = message; };
        const showSaveProgress = () => {
            if (!saveProgress) return;
            saveProgress.classList.add('is-visible');
            saveSpinner?.classList.remove('is-hidden');
            saveCheck?.classList.add('is-hidden');
            saveContinue?.classList.add('is-hidden');
            if (saveProgressTitle) saveProgressTitle.textContent = 'Saving grades…';
            if (saveProgressMessage) saveProgressMessage.textContent = 'Please wait while the academic record is updated.';
        };
        const showSaveSuccess = message => {
            if (!saveProgress) return;
            saveSpinner?.classList.add('is-hidden');
            saveCheck?.classList.remove('is-hidden');
            saveContinue?.classList.remove('is-hidden');
            if (saveProgressTitle) saveProgressTitle.textContent = 'Grades saved';
            if (saveProgressMessage) saveProgressMessage.textContent = message || 'The grade summary is being refreshed.';
        };
        const markUnsaved = () => {
            if (savedConfirmation) { savedConfirmation.hidden = true; savedConfirmation.classList.add('hidden'); }
            if (saveButton) { saveButton.textContent = 'Save grades'; saveButton.classList.remove('bg-emerald-600', 'hover:bg-emerald-700'); saveButton.classList.add('bg-blue-600', 'hover:bg-blue-700'); }
        };
        const markSaved = () => {
            if (savedConfirmation) { savedConfirmation.hidden = false; savedConfirmation.classList.remove('hidden'); }
            if (saveButton) { saveButton.textContent = '✓ Saved'; saveButton.classList.remove('bg-blue-600', 'hover:bg-blue-700'); saveButton.classList.add('bg-emerald-600', 'hover:bg-emerald-700'); }
        };
        const saveDraft = () => {
            if (!studentId.value) return;
            try {
                const values = Object.fromEntries(Array.from(list.querySelectorAll('input[name]')).map(input => [input.name, input.value]));
                localStorage.setItem(draftKey(), JSON.stringify(values));
            } catch (_) { /* Local draft storage is optional. */ }
        };
        const restoreDraft = () => {
            try {
                const values = JSON.parse(localStorage.getItem(draftKey()) || '{}');
                list.querySelectorAll('input[name]').forEach(input => {
                    if (Object.prototype.hasOwnProperty.call(values, input.name)) input.value = values[input.name];
                });
                return Object.keys(values).length > 0;
            } catch (_) { return false; }
        };
        const clearDraft = () => {
            try { localStorage.removeItem(draftKey()); } catch (_) { /* Ignore unavailable local storage. */ }
        };
        const gradeField = (subject, quarterName, value) => {
            const input = document.createElement('input');
            input.type = 'number'; input.name = `grades[${subject}][${quarterName}]`; input.min = '0'; input.max = '100'; input.step = '0.01';
            input.inputMode = 'decimal'; input.placeholder = '—'; input.value = value ?? '';
            input.setAttribute('aria-label', `${quarterName.toUpperCase()} grade for ${subject}`);
            input.className = 'w-full min-w-0 rounded-md border border-slate-300 bg-white px-1 py-1.5 text-center text-xs font-bold text-slate-900 focus:ring-2 focus:ring-blue-500 dark:border-slate-700 dark:bg-slate-950 dark:text-white';
            return input;
        };
        const updateFinal = row => {
            const values = Array.from(row.querySelectorAll('input[name]'))
                .map(input => input.value.trim() === '' ? null : Number(input.value))
                .filter(value => value !== null && Number.isFinite(value));
            const final = row.querySelector('[data-subject-final]');
            if (!final) return;
            if (!values.length) {
                final.textContent = '—';
                final.className = 'px-1 py-1 text-center text-xs font-bold text-slate-400';
                return;
            }
            const value = Math.round((values.reduce((sum, grade) => sum + grade, 0) / values.length) * 100) / 100;
            final.textContent = value.toFixed(2);
            final.className = `px-1 py-1 text-center text-xs font-black ${value >= 75 ? 'text-emerald-700 dark:text-emerald-400' : 'text-rose-700 dark:text-rose-400'}`;
        };
        const gradeTable = subjects => {
            const table = document.createElement('table');
            table.className = 'w-full table-fixed text-left text-xs';
            const head = document.createElement('thead');
            head.className = 'sticky top-0 bg-white text-[11px] font-black uppercase tracking-wide text-slate-500 dark:bg-slate-900 dark:text-slate-400';
            head.innerHTML = '<tr><th class="w-[35%] px-1 py-2">Subject</th><th class="px-1 py-2 text-center">Q1</th><th class="px-1 py-2 text-center">Q2</th><th class="px-1 py-2 text-center">Q3</th><th class="px-1 py-2 text-center">Q4</th><th class="px-1 py-2 text-center">Final</th></tr>';
            const body = document.createElement('tbody');
            body.className = 'divide-y divide-slate-100 dark:divide-slate-800';
            subjects.forEach(item => {
                const row = document.createElement('tr');
                const label = document.createElement('th');
                label.scope = 'row'; label.className = 'truncate px-1 py-2 font-bold text-slate-800 dark:text-slate-100'; label.textContent = item.subject;
                row.appendChild(label);
                ['q1', 'q2', 'q3', 'q4'].forEach(quarterName => {
                    const cell = document.createElement('td'); cell.className = 'px-1 py-1';
                    cell.appendChild(gradeField(item.subject, quarterName, item[quarterName])); row.appendChild(cell);
                });
                const final = document.createElement('td');
                final.setAttribute('data-subject-final', '');
                row.appendChild(final);
                body.appendChild(row);
                updateFinal(row);
            });
            table.append(head, body);
            return table;
        };
        const openModal = async button => {
            trigger = button;
            const studentGrade = Number(button.dataset.grade || 0);
            const name = button.dataset.studentName || 'Student';
            list.replaceChildren();
            studentId.value = button.dataset.studentId || '';
            actions.hidden = true;
            markUnsaved();
            if (studentGrade >= 7 && studentGrade <= 10) {
                title.textContent = 'Junior High academic record';
                copy.textContent = `${name} · Grade ${studentGrade} · Enter Q1–Q4 beside each subject.`;
                showMessage('Loading subject grades…');
            } else {
                title.textContent = 'Senior High subjects';
                copy.textContent = `${name} · Grade ${studentGrade}`;
                const item = document.createElement('li');
                item.className = 'rounded-xl bg-amber-50 px-3 py-3 font-semibold text-amber-900 dark:bg-amber-500/10 dark:text-amber-100';
                item.textContent = 'Strand-specific subjects will be configured later.';
                list.appendChild(item);
                showMessage('');
            }
            modal.classList.remove('hidden');
            modal.classList.add('flex');
            modal.querySelector('[data-student-subjects-close]')?.focus();
            if (studentGrade < 7 || studentGrade > 10) return;
            try {
                const response = await fetch(`student-subject-grades.php?student_id=${encodeURIComponent(studentId.value)}`, { headers: { Accept: 'application/json' } });
                const result = await response.json();
                if (!response.ok || !Array.isArray(result.subjects)) throw new Error(result.message || 'Could not load grades.');
                list.replaceChildren(gradeTable(result.subjects));
                actions.hidden = false;
                const restored = restoreDraft();
                list.querySelectorAll('tr').forEach(updateFinal);
                showMessage(restored
                    ? 'Your unsaved inputs were restored on this device.'
                    : 'Final grades update automatically. Three consistently failed subjects are sent for administrator review.');
                list.querySelector('input')?.focus();
            } catch (error) {
                showMessage(error.message || 'Could not load grades. Refresh and try again.');
            }
        };
        document.addEventListener('dblclick', event => {
            const button = event.target.closest('[data-grade-row]');
            if (button) openModal(button);
        });
        document.addEventListener('keydown', event => {
            const button = event.target.closest?.('[data-student-subjects-trigger]');
            if (button && (event.key === 'Enter' || event.key === ' ')) {
                event.preventDefault();
                openModal(button);
            }
            if (event.key === 'Escape' && modal && !modal.classList.contains('hidden')) closeModal();
        });
        modal?.querySelectorAll('[data-student-subjects-close]').forEach(button => button.addEventListener('click', closeModal));
        modal?.addEventListener('click', event => { if (event.target === modal) closeModal(); });
        list?.addEventListener('input', event => {
            const input = event.target.closest('input[name]');
            if (!input) return;
            updateFinal(input.closest('tr'));
            saveDraft();
            markUnsaved();
        });
        list?.addEventListener('change', event => {
            const input = event.target.closest('input[name]');
            if (!input || input.value.trim() === '') return;
            const value = Number(input.value);
            input.value = Number.isFinite(value) ? String(Math.min(100, Math.max(0, Math.round(value * 100) / 100))) : '';
            updateFinal(input.closest('tr'));
            saveDraft();
            markUnsaved();
        });
        form?.addEventListener('submit', async event => {
            event.preventDefault();
            if (saving) return;
            saving = true;
            const submit = saveButton;
            if (submit) submit.disabled = true;
            showMessage('Saving grades…');
            showSaveProgress();
            try {
                const response = await fetch('save-student-subject-grades.php', { method: 'POST', body: new FormData(form), headers: { Accept: 'application/json' } });
                const result = await response.json();
                if (!response.ok) throw new Error(result.message || 'Could not save grades.');
                clearDraft();
                markSaved();
                closeModal();
                showSaveSuccess(result.message || 'The grade record was updated.');
            } catch (error) {
                markUnsaved();
                showMessage(error.message || 'Could not save grades. Your entries are still here.');
                saveProgress?.classList.remove('is-visible');
            } finally {
                saving = false;
                if (submit) submit.disabled = false;
            }
        });
        saveContinue?.addEventListener('click', () => window.location.reload());
    })();

    const clearFilters = document.getElementById('clear-student-filters');
    const studentSearch = document.getElementById('student-search');
    if (clearFilters && studentSearch) {
        clearFilters.onclick = () => {
            studentSearch.value = '';
            studentSearch.dispatchEvent(new Event('input'));
        };
    }

    // Filter the section cards in place so switching grades never reloads the
    // page or loses the roster the teacher is currently reviewing.
    document.addEventListener('capsule:change', event => {
        if (event.detail.name !== 'grade_filter') return;
        const grade = event.detail.value;
        const rosterGrade = <?= json_encode((string) $grade) ?>;
        const gradeLabel = Number(grade) >= 11 ? `SHS ${grade}` : `Grade ${grade}`;
        let visible = 0;
        document.querySelectorAll('[data-section-card]').forEach(card => {
            const show = card.dataset.sectionGrade === grade;
            card.hidden = !show;
            if (show) visible++;
        });
        const label = document.getElementById('section-count-label');
        if (label) label.textContent = `${visible} section${visible === 1 ? '' : 's'} assigned`;
        const note = document.getElementById('grade-filter-note');
        if (note) {
            const differs = grade !== rosterGrade;
            note.hidden = !differs;
            note.textContent = differs
                ? `Section cards are filtered to ${gradeLabel}. Open a section above to switch the roster.`
                : '';
        }
    });
</script>

<script>
    (() => {
        const grades = document.getElementById('quarterly-grades');
        if (!grades || grades.dataset.readonly === 'true') return;
        const form = grades.querySelector('form');
        const rows = Array.from(grades.querySelectorAll('[data-grade-row]'));
        const inputs = Array.from(grades.querySelectorAll('[data-quarter-input]'));
        const savedValues = new Map(inputs.map(input => [input, input.value]));
        const status = grades.querySelector('[data-grade-status]');
        let saving = false;

        function markDirty(row) {
            row.toggleAttribute('data-dirty', Array.from(row.querySelectorAll('[data-quarter-input]'))
                .some(input => input.value !== savedValues.get(input)));
        }

        const visibleInputs = () => inputs.filter(input => !input.readOnly && !input.disabled
            && !input.closest('[data-grade-row]').hidden);

        function renderRemark(cell, remark) {
            const tone = remark === 'Passed'
                ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-300'
                : (remark === 'Failed'
                    ? 'bg-rose-50 text-rose-700 dark:bg-rose-500/10 dark:text-rose-300'
                    : 'bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400');
            cell.innerHTML = `<span class="inline-flex rounded-full px-2.5 py-1 text-xs font-bold ${tone}">${remark || 'Not graded'}</span>`;
        }

        function recalculate(row) {
            const inputs = Array.from(row.querySelectorAll('[data-quarter-input]'));
            const values = inputs
                .map(input => input.value.trim() === '' ? null : Number(input.value))
                .filter(value => value !== null && Number.isFinite(value));
            const finalCell = row.querySelector('[data-final]');
            const remarkCell = row.querySelector('[data-remark]');
            if (!finalCell || !remarkCell) return;
            if (!values.length) {
                finalCell.textContent = '—';
                renderRemark(remarkCell, '');
                return;
            }
            const finalGrade = Math.round((values.reduce((total, value) => total + value, 0) / values.length) * 100) / 100;
            finalCell.textContent = finalGrade.toFixed(2);
            renderRemark(remarkCell, finalGrade >= 75 ? 'Passed' : 'Failed');
        }

        function setActiveQuarter(quarter) {
            window.activeGradingQuarter = Number(quarter);
            grades.querySelectorAll('[data-quarter]').forEach(cell => {
                const active = cell.dataset.quarter === String(quarter);
                cell.classList.toggle('is-active-quarter', active);
                const input = cell.querySelector('[data-quarter-input]');
                input.readOnly = !active;
                input.tabIndex = active ? 0 : -1;
                // Keep the student's name while updating the active-quarter label.
                input.setAttribute('aria-label', (active ? 'Active quarter: ' : '')
                    + input.getAttribute('aria-label').replace(/^Active quarter: /, ''));
            });
            grades.querySelectorAll('[data-quarter-head]').forEach(head => {
                const active = head.dataset.quarterHead === String(quarter);
                head.classList.toggle('text-blue-700', active);
                head.classList.toggle('dark:text-blue-400', active);
            });
        }

        grades.addEventListener('input', event => {
            const input = event.target.closest('[data-quarter-input]');
            if (input) {
                const row = input.closest('[data-grade-row]');
                recalculate(row);
                markDirty(row);
            }
        });

        grades.addEventListener('change', event => {
            const input = event.target.closest('[data-quarter-input]');
            if (!input || input.value.trim() === '') return;
            let value = Number(input.value);
            if (!Number.isFinite(value)) {
                input.value = '';
            } else {
                value = Math.min(100, Math.max(0, value));
                input.value = String(Math.round(value * 100) / 100);
            }
            recalculate(input.closest('[data-grade-row]'));
            markDirty(input.closest('[data-grade-row]'));
        });

        grades.addEventListener('keydown', event => {
            const input = event.target.closest('[data-quarter-input]');
            if (!input || input.readOnly || event.isComposing) return;
            if (['ArrowUp', 'ArrowDown', 'Enter'].includes(event.key)) {
                event.preventDefault();
            } else if (event.key === 'Tab' && !event.ctrlKey && !event.altKey && !event.metaKey) {
                const fields = visibleInputs();
                const next = fields[fields.indexOf(input) + (event.shiftKey ? -1 : 1)];
                // At either edge let the browser reach normal controls (including Save).
                if (next) {
                    event.preventDefault();
                    next.focus();
                }
            }
        });

        grades.addEventListener('wheel', event => {
            if (event.target.matches('[data-quarter-input]') && event.target === document.activeElement) {
                event.preventDefault();
            }
        }, { passive: false });

        grades.addEventListener('capsule:change', event => {
            if (event.detail.name !== 'quarter_period') return;
            setActiveQuarter(event.detail.value);
            const url = new URL(location.href);
            url.searchParams.set('quarter', event.detail.value);
            history.replaceState(null, '', url);
            document.querySelectorAll('[data-section-card]').forEach(link => { const target = new URL(link.href); target.searchParams.set('quarter', event.detail.value); link.href = target.href; });
            visibleInputs()[0]?.focus({ preventScroll: true });
        });

        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (saving) return;
            const payload = new FormData(form);
            if (event.submitter?.name) payload.append(event.submitter.name, event.submitter.value);
            // Snapshot values so edits made during a request remain marked unsaved.
            const submittedValues = new Map(inputs.map(input => [input, input.value]));
            saving = true;
            const buttons = Array.from(form.querySelectorAll('button[type="submit"]'));
            buttons.forEach(button => { button.disabled = true; });
            if (status) {
                status.hidden = false;
                status.textContent = 'Saving grades…';
            }
            try {
                const response = await fetch(form.action, {
                    method: 'POST', body: payload, headers: { Accept: 'application/json' },
                });
                if (!response.ok) throw new Error('Save request failed');
                const result = await response.json();
                if (!Array.isArray(result.saved_ids) || typeof result.message !== 'string') {
                    throw new Error('Unexpected save response');
                }
                const savedIds = new Set(result.saved_ids.map(String));
                rows.forEach(row => {
                    if (!savedIds.has(row.dataset.studentId)) return;
                    row.querySelectorAll('[data-quarter-input]').forEach(input => {
                        savedValues.set(input, submittedValues.get(input));
                    });
                    markDirty(row);
                });
                if (status) status.textContent = result.message;
            } catch (error) {
                if (status) status.textContent = 'Could not confirm the save. Your entries are still here. Check your connection or session and try again.';
            } finally {
                saving = false;
                buttons.forEach(button => { button.disabled = false; });
            }
        });

        window.addEventListener('beforeunload', event => {
            if (inputs.some(input => input.value !== savedValues.get(input))) { event.preventDefault(); event.returnValue = ''; }
        });
        grades.querySelectorAll('[data-grade-row]').forEach(recalculate);
        setActiveQuarter(grades.dataset.activeQuarter || document.querySelector('[data-capsule-group="quarter_period"]')?.dataset.capsuleValue || '1');
    })();
</script>
<?php teacherFoot(); ?>
