<?php
require '../config/db_conn.php';
require '../includes/student-profile-schema.php';
require '../includes/section-catalog-schema.php';
require_once '../includes/student-promotion-schema.php';
require_once '../includes/student-status-schema.php';
require_once '../includes/promotion-policy-schema.php';
require_once '../includes/teacher-profile-schema.php';
require_once '../includes/student-honor-schema.php';
ensureStudentProfileColumns($conn);
ensureSectionCatalogColumns($conn);
ensureStudentPromotionSchema($conn);
ensureStudentStatusManagementSchema($conn);
ensureStudentHonorSchema($conn);
require 'page-guard.php';
require '../includes/csrf-token.php';
require 'components.php';

$limit = 15;
$today = date('Y-m-d');
$view = strtolower(trim((string) ($_GET['view'] ?? 'active')));
if (!in_array($view, ['active', 'archived', 'retention'], true)) {
    $view = 'active';
}
$isArchivedView = $view === 'archived';
$isRetentionView = $view === 'retention';
$setting = $conn->query('SELECT ACTIVE_SCHOOL_YEAR FROM school_year_settings WHERE ID=1')->fetch_assoc();
$schoolYear = (string) ($setting['ACTIVE_SCHOOL_YEAR'] ?? '');

// One page now owns both rosters. The two predicates are deliberately exact so
// the list, the SQL count, and the pager always report the same records.
// Graduates are archived from the active roster while keeping their explicit
// ENROLLMENT_STATUS='Graduated' marker. STUDENT_STATUS is the shared archival
// marker for both manual archives and year-end graduation.
$studentWhere = $isArchivedView
    ? "(s.ENROLLMENT_STATUS IN ('Archived','Graduated') OR COALESCE(s.STUDENT_STATUS,'Active')='Archived')"
    : "(COALESCE(NULLIF(s.ENROLLMENT_STATUS,''),'Enrolled') NOT IN ('Archived','Graduated','Transferred','Dropped','Kickout','Expelled') AND COALESCE(s.STUDENT_STATUS,'Active')<>'Archived')";

$honorStudents = [];
$honorStudentIds = [];
if (!$isArchivedView && !$isRetentionView && $schoolYear !== '') {
    $honorRoster = $conn->query("SELECT s.STUDENT_ID,s.STUDENT_NAME,s.FIRST_NAME,s.MIDDLE_NAME,s.LAST_NAME,s.GRADE,s.STRAND,s.SECTION
        FROM students s WHERE s.ENROLLMENT_STATUS='Enrolled' AND COALESCE(s.IS_ARCHIVED,0)=0 AND COALESCE(s.STUDENT_STATUS,'Active')<>'Archived'
        ORDER BY s.GRADE,s.SECTION,s.LAST_NAME,s.FIRST_NAME,s.STUDENT_NAME");
    $honorStudents = $honorRoster->fetch_all(MYSQLI_ASSOC);
    $honorStmt = $conn->prepare("SELECT h.STUDENT_ID FROM student_honor_designations h
        JOIN students s ON TRIM(s.STUDENT_ID)=TRIM(h.STUDENT_ID)
        WHERE h.SCHOOL_YEAR=? AND s.ENROLLMENT_STATUS='Enrolled' AND COALESCE(s.IS_ARCHIVED,0)=0 AND COALESCE(s.STUDENT_STATUS,'Active')<>'Archived'");
    $honorStmt->bind_param('s', $schoolYear);
    $honorStmt->execute();
    foreach ($honorStmt->get_result() as $honorRow) {
        $honorStudentIds[trim((string) $honorRow['STUDENT_ID'])] = true;
    }
}

$totalStudents = 0;
if ($isRetentionView) {
    $stmt = $conn->prepare("SELECT s.*, rq.REQUESTED_AT, rq.REQUESTED_BY, rq.REQUEST_REASON, rq.REASON_CATEGORY
        FROM student_retention_requests rq
        JOIN students s ON TRIM(s.STUDENT_ID)=TRIM(rq.STUDENT_ID)
        /* Historical subject-grade data is intentionally not used for retention requests.
            SELECT STUDENT_ID,SCHOOL_YEAR,COUNT(SUBJECT) AS academic_records,
                SUM(CASE WHEN RESULT='Failed' OR (FINAL_GRADE IS NOT NULL AND FINAL_GRADE < 75) THEN 1 ELSE 0 END) AS failed_subjects,
                GROUP_CONCAT(CONCAT(SUBJECT, ' (Q1 ', COALESCE(Q1_GRADE, '—'), ', Q2 ', COALESCE(Q2_GRADE, '—'), ', Q3 ', COALESCE(Q3_GRADE, '—'), ', Q4 ', COALESCE(Q4_GRADE, '—'), ')') ORDER BY SUBJECT SEPARATOR ' | ') AS academic_summary
            FROM student_subject_results WHERE SCHOOL_YEAR=? GROUP BY STUDENT_ID,SCHOOL_YEAR
        */
        WHERE rq.SCHOOL_YEAR=? AND rq.STATUS='Pending' AND rq.REQUESTED_BY>0 AND $studentWhere
        ORDER BY rq.REQUESTED_AT ASC,s.LAST_NAME,s.FIRST_NAME");
    $stmt->bind_param('s', $schoolYear);
    $stmt->execute();
    $result = $stmt->get_result();
    $totalStudents = $result->num_rows;
} else {
    $countStmt = $conn->prepare("SELECT COUNT(*) AS total FROM students s WHERE $studentWhere");
    $countStmt->execute();
    $totalStudents = (int) ($countStmt->get_result()->fetch_assoc()['total'] ?? 0);

if ($isArchivedView) {
    $stmt = $conn->prepare(
        "SELECT s.*, (SELECT COUNT(*) FROM attendance a WHERE TRIM(a.STUDENT_ID)=TRIM(s.STUDENT_ID)) attendance_records
         FROM students s
         WHERE $studentWhere
         ORDER BY s.LAST_NAME, s.FIRST_NAME, s.GRADE, s.SECTION",
    );
} else {
    $stmt = $conn->prepare(
        "SELECT s.*,
            (SELECT COUNT(*) FROM attendance a WHERE TRIM(a.STUDENT_ID)=TRIM(s.STUDENT_ID) AND DATE(a.TIME_IN)=?) attended_today,
            (SELECT a.ATTENDANCE_REMARK FROM attendance a WHERE TRIM(a.STUDENT_ID)=TRIM(s.STUDENT_ID) AND DATE(a.TIME_IN)=? ORDER BY a.ID DESC LIMIT 1) attendance_remark
         FROM students s
         WHERE $studentWhere
         ORDER BY s.LAST_NAME, s.FIRST_NAME, s.GRADE, s.SECTION",
    );
    $stmt->bind_param('ss', $today, $today);
}
$stmt->execute();
$result = $stmt->get_result();
}

// One active, ordered catalog supplies PHP options and browser filters.
$sectionCatalog = studentSectionPlacementOptions($conn);
// Labels come from explicit school policy; section order never implies honor status.
$honorSectionMap = promotionHonorSectionMap($conn);

// Archived status remains available only in the archived roster.
$statusItems = $isArchivedView
    ? [['value'=>'','label'=>'All'],['value'=>'Graduated','label'=>'Graduated'],['value'=>'Transferred','label'=>'Transferred'],['value'=>'Dropped','label'=>'Dropped'],['value'=>'Expelled','label'=>'Expelled']]
    : [['value'=>'','label'=>'All Statuses'],['value'=>'Enrolled','label'=>'Enrolled'],['value'=>'Pending','label'=>'Pending strand placement']];

$gradeItems = [['value' => '', 'label' => 'All Grades']];
foreach ([7, 8, 9, 10, 11, 12] as $grade) {
    $gradeItems[] = ['value' => (string) $grade, 'label' => 'Grade ' . $grade];
}

$statusClassMap = [
    'Enrolled' => 'bg-emerald-50 text-emerald-700',
    'Transferred' => 'bg-blue-50 text-blue-700',
    'Dropped' => 'bg-rose-50 text-rose-700',
    'Expelled' => 'bg-orange-50 text-orange-700',
    'Graduated' => 'bg-violet-50 text-violet-700',
    'Archived' => 'bg-amber-50 text-amber-700',
    'Pending' => 'bg-amber-50 text-amber-700',
];

$viewPillActive = 'rounded-full bg-blue-600 text-white font-black text-sm px-4 py-2 shadow-md transition-all';
$viewPillInactive = 'rounded-full text-slate-600 hover:text-slate-900 dark:text-slate-400 dark:hover:text-white font-bold text-sm px-4 py-2 transition-all';
$viewToggle = '<nav class="inline-flex flex-wrap items-center gap-1 rounded-full border border-slate-200 bg-white p-1 shadow-sm dark:border-slate-800 dark:bg-slate-900/90" aria-label="Student records view">'
    . '<a href="student-list.php?view=active" class="' . (!$isArchivedView && !$isRetentionView ? $viewPillActive : $viewPillInactive) . '"'
    . (!$isArchivedView && !$isRetentionView ? ' aria-current="page"' : '') . '>Active</a>'
    . '<a href="student-list.php?view=retention" class="' . ($isRetentionView ? $viewPillActive : $viewPillInactive) . '"'
    . ($isRetentionView ? ' aria-current="page"' : '') . '>Retention</a>'
    . '<a href="student-list.php?view=archived" class="' . ($isArchivedView ? $viewPillActive : $viewPillInactive) . '"'
    . ($isArchivedView ? ' aria-current="page"' : '') . '>Archived</a>'
    . '</nav>';

adminHead($isRetentionView ? 'Retention review' : ($isArchivedView ? 'Archived students' : 'Students'));
adminSidebar(
    'students',
    $isRetentionView ? 'Retention review' : ($isArchivedView ? 'Archived students' : 'Students'),
    $isRetentionView ? 'Review documented teacher retention requests' : ($isArchivedView ? 'Archived student records' : 'Search profiles and filter by grade or section'),
);
?>
<div class="w-full flex-1 min-w-0 max-w-full space-y-6"<?= $isRetentionView ? ' data-retention-pending-count="' . $totalStudents . '"' : '' ?>>
<div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 w-full">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
        <p class="text-sm font-semibold text-slate-500">
            <?= $totalStudents ?> <?= $isRetentionView ? 'pending retention request' : ($isArchivedView ? 'archived' : 'active') ?>
            <?= $isRetentionView ? ($totalStudents === 1 ? '' : 's') : 'student' . ($totalStudents === 1 ? '' : 's') ?>
        </p>
        <?= $viewToggle ?>
    </div>
    <?php if (!$isArchivedView && !$isRetentionView): ?>
    <div class="flex flex-col gap-3 sm:flex-row">
        <a href="import-students.php" class="btn btn-success"
            aria-label="Import students from a CSV or Excel spreadsheet"><?= icon('upload') ?> Import CSV / Excel</a>
        <button type="button" id="open-honor-students" class="btn btn-secondary shrink-0">
            Honor Students <span id="honor-student-count" class="ml-1 rounded-full bg-violet-100 px-2 py-0.5 text-xs font-black text-violet-800"><?= count($honorStudentIds) ?></span>
        </button>
        <a href="add-student.php" class="btn btn-primary shrink-0">Add student</a>
    </div>
    <?php endif; ?>
</div>

<?php
require_once __DIR__ . '/../includes/student-placement-options.php';

// Shared pill class strings: js/capsule-control.js rewrites className on every
// selection change, so the same strings must be mirrored into the group's
// data-capsule-active-class / data-capsule-inactive-class attributes.
$filterPillActiveClass = 'filter-pill filter-pill-active';
$filterPillInactiveClass = 'filter-pill filter-pill-inactive';

?>
<div class="card w-full">
    <div class="card-body space-y-3">
        <!-- Grade is the first step in section filtering. -->
        <div class="min-w-0">
            <p class="filter-label">Grade level</p>
            <div class="filter-pills" role="group" aria-label="Filter by grade"
                data-capsule-group="grade_filter" data-capsule-value=""
                data-capsule-active-class="<?= htmlspecialchars($filterPillActiveClass, ENT_QUOTES) ?>"
                data-capsule-inactive-class="<?= htmlspecialchars($filterPillInactiveClass, ENT_QUOTES) ?>">
                <?php foreach ($gradeItems as $gradeItem): ?>
                <button type="button"
                    class="<?= $gradeItem['value'] === '' ? $filterPillActiveClass : $filterPillInactiveClass ?>"
                    data-capsule-item data-value="<?= htmlspecialchars((string) $gradeItem['value'], ENT_QUOTES) ?>"
                    aria-pressed="<?= $gradeItem['value'] === '' ? 'true' : 'false' ?>"><?= htmlspecialchars($gradeItem['label']) ?></button>
                <?php endforeach; ?>
            </div>
            <select id="grade-filter" class="sr-only" tabindex="-1" aria-hidden="true">
                <option value="">All Grades</option>
                <?php foreach ([7, 8, 9, 10, 11, 12] as $grade): ?>
                <option value="<?= $grade ?>">Grade <?= $grade ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="flex w-full flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end">
            <div id="section-filter-container" class="table-filter-control w-full min-w-0 flex-1 sm:min-w-64">
                <label for="section-filter" class="filter-label">Section</label>
                <select id="section-filter" class="field min-h-11 py-2 pr-10 text-base leading-6 [&>option]:text-base disabled:opacity-60" data-always-visible="true" disabled>
                    <option value="">All Sections</option>
                </select>
            </div>
            <?php if (!$isRetentionView): ?><div class="table-filter-control w-full min-w-0 flex-1 sm:min-w-64">
                <?php if ($isArchivedView): ?>
                <p class="filter-label">Archive category</p>
                <div class="filter-pills" role="group" aria-label="Filter archived students by category"
                    data-capsule-group="status_filter" data-capsule-value=""
                    data-capsule-active-class="<?= htmlspecialchars($filterPillActiveClass, ENT_QUOTES) ?>"
                    data-capsule-inactive-class="<?= htmlspecialchars($filterPillInactiveClass, ENT_QUOTES) ?>">
                    <?php foreach ($statusItems as $statusItem): ?>
                    <button type="button" class="<?= $statusItem['value'] === '' ? $filterPillActiveClass : $filterPillInactiveClass ?>"
                        data-capsule-item data-value="<?= htmlspecialchars($statusItem['value'], ENT_QUOTES) ?>"
                        aria-pressed="<?= $statusItem['value'] === '' ? 'true' : 'false' ?>"><?= htmlspecialchars($statusItem['label']) ?></button>
                    <?php endforeach; ?>
                </div>
                <select id="status-filter" class="sr-only" tabindex="-1" aria-hidden="true">
                    <?php foreach ($statusItems as $statusItem): ?><option value="<?= htmlspecialchars($statusItem['value'], ENT_QUOTES) ?>"><?= htmlspecialchars($statusItem['label']) ?></option><?php endforeach; ?>
                </select>
                <?php else: ?>
                <label for="status-filter" class="filter-label">Enrollment Status</label>
                <select id="status-filter" class="field min-h-11 py-2 pr-10 text-base leading-6 [&>option]:text-base">
                    <?php foreach ($statusItems as $statusItem): ?>
                    <option value="<?= htmlspecialchars($statusItem['value'], ENT_QUOTES) ?>"><?= htmlspecialchars($statusItem['label']) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php endif; ?>
            </div><?php endif; ?>
            <div id="strand-filter-container" class="table-filter-control w-full min-w-0 flex-1 sm:min-w-[12rem]" hidden>
                <label for="strand-filter" class="filter-label">Strand</label>
                <select id="strand-filter" class="field h-11" disabled>
                    <option value="">All Strands</option>
                    <?php foreach (array_keys($sectionCatalog[11]) as $strandOption): ?>
                    <option value="<?= htmlspecialchars($strandOption, ENT_QUOTES) ?>"><?= htmlspecialchars($strandOption) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="flex w-full flex-col gap-3 sm:flex-row sm:items-end">
            <div class="table-filter-control min-w-0 flex-1">
                <label for="student-search" class="filter-label">Search</label>
                <input type="search" id="student-search" class="field h-11" placeholder="Student name or LRN">
            </div>
            <button type="button" id="clear-student-filters"
                class="btn btn-secondary h-11 w-full shrink-0 px-4 text-sm font-semibold sm:w-auto">Clear Filters</button>
        </div>
    </div>
</div>

<div class="w-full <?= $isArchivedView ? 'overflow-hidden' : 'overflow-x-auto' ?> rounded-2xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 shadow-sm">
        <table class="<?= $isArchivedView ? 'table-fixed' : 'min-w-[1100px]' ?> w-full text-left border-collapse text-sm">
            <thead class="bg-slate-50 text-xs uppercase tracking-wider text-slate-500">
                <tr>
                    <th class="<?= $isArchivedView ? 'w-[4%]' : 'w-12' ?> whitespace-nowrap px-3 py-3 text-center text-xs font-black uppercase tracking-wider text-slate-400">#</th>
                    <?php if ($isRetentionView): ?>
                    <th class="whitespace-nowrap px-5 py-4">LRN</th>
                    <th class="whitespace-nowrap px-5 py-4">Student</th>
                    <?php else: ?>
                    <th class="<?= $isArchivedView ? 'w-[20%]' : '' ?> px-3 py-4 lg:px-5">Student</th>
                    <th class="<?= $isArchivedView ? 'w-[12%]' : '' ?> px-3 py-4 lg:px-5">LRN</th>
                    <?php endif; ?>
                    <th class="<?= $isArchivedView ? 'w-[8%]' : '' ?> whitespace-nowrap px-3 py-4 lg:px-5">Grade</th>
                    <th class="<?= $isArchivedView ? 'w-[10%]' : '' ?> whitespace-nowrap px-3 py-4 lg:px-5">Section</th>
                    <?php if ($isRetentionView): ?>
                    <th class="whitespace-nowrap px-5 py-4">Requested</th>
                    <th class="whitespace-nowrap px-5 py-4">Retention reason</th>
                    <th class="whitespace-nowrap px-5 py-4">Retention</th>
                    <?php elseif ($isArchivedView): ?>
                    <th class="w-[10%] whitespace-nowrap px-3 py-4 lg:px-5" title="Attendance records">Records</th>
                    <th class="w-[10%] whitespace-nowrap px-3 py-4 lg:px-5">Status</th>
                    <th class="w-[16%] px-3 py-4 lg:px-5">Archive reason</th>
                    <?php else: ?>
                    <th class="whitespace-nowrap px-5 py-4">Status</th>
                    <th class="whitespace-nowrap px-5 py-4">Today</th>
                    <?php endif; ?>
                    <th class="<?= $isArchivedView ? 'w-[10%]' : '' ?> whitespace-nowrap px-3 py-4 lg:px-5"></th>
                </tr>
            </thead>
            <tbody id="student-rows" class="divide-y divide-slate-100" data-page-size="<?= $limit ?>"
                data-total="<?= $totalStudents ?>"
                data-archived-view="<?= $isArchivedView ? 'true' : 'false' ?>"
                data-honor-sections="<?= htmlspecialchars(json_encode($honorSectionMap), ENT_QUOTES) ?>"
                data-section-catalog="<?= htmlspecialchars(json_encode($sectionCatalog), ENT_QUOTES) ?>"
                <?php if (!$isArchivedView && !$isRetentionView): ?>data-empty-action-url="add-student.php"
                data-empty-title="No students have been added yet."
                data-empty-detail="Add a student or import a class list to begin."<?php elseif ($isRetentionView): ?>
                data-empty-title="No pending retention requests."
                data-empty-detail="Teacher retention requests with a documented reason will appear here for review."<?php else: ?>
                data-empty-title="No archived students."
                data-empty-detail="Profiles archived from the active roster will appear here."<?php endif; ?>>
                <?php while ($row = $result->fetch_assoc()): ?>
                <?php
                    $displayName = trim(($row['LAST_NAME'] ?? '') . ', ' . ($row['FIRST_NAME'] ?? '') . (!empty($row['MIDDLE_NAME']) ? ', ' . $row['MIDDLE_NAME'] : ''), ', ') ?: $row['STUDENT_NAME'];
                    $archiveReason = trim((string) ($row['ARCHIVE_REASON'] ?? ''));
                    if ($isRetentionView) {
                        $rowStatus = 'Pending';
                    } elseif ($isArchivedView) {
                        $rowStatus = match (true) {
                            ($row['ENROLLMENT_STATUS'] ?? '') === 'Graduated' => 'Graduated',
                            stripos($archiveReason, 'transfer') !== false => 'Transferred',
                            stripos($archiveReason, 'drop') !== false => 'Dropped',
                            ($row['ENROLLMENT_STATUS'] ?? '') === 'Expelled' || stripos($archiveReason, 'kickout') !== false || stripos($archiveReason, 'kicked out') !== false => 'Expelled',
                            default => 'Archived',
                        };
                    } else {
                        $rowStatus = ($row['STUDENT_STATUS'] ?? 'Active') === 'Pending'
                            ? 'Pending'
                            : (string) ($row['ENROLLMENT_STATUS'] ?? 'Enrolled');
                    }
                    $rowStatusClass = $statusClassMap[$rowStatus] ?? 'bg-slate-100 text-slate-700';
                    $consistentFailures = [];
                ?>
                <tr class="hover:bg-slate-50" data-grade="<?= (int) $row['GRADE'] ?>"
                    data-section="<?= htmlspecialchars($row['SECTION'] ?? '') ?>"
                    data-strand="<?= htmlspecialchars($row['STRAND'] ?? '') ?>"
                    data-status="<?= htmlspecialchars($rowStatus) ?>"
                    data-search="<?= htmlspecialchars($displayName . ' ' . $row['STUDENT_ID'], ENT_QUOTES) ?>">
                    <td class="student-index <?= $isArchivedView ? 'w-[4%]' : 'w-12' ?> whitespace-nowrap px-3 py-3 text-center text-sm font-semibold text-slate-400"></td>
                    <?php if ($isRetentionView): ?>
                    <td class="whitespace-nowrap px-5 py-4 text-slate-600"><?= htmlspecialchars($row['STUDENT_ID']) ?></td>
                    <td class="min-w-[11rem] max-w-[15rem] px-3 py-4">
                        <div class="flex min-w-0 items-center gap-3"><img src="../<?= htmlspecialchars($row['IMAGE_PATH']) ?>"
                                alt="" class="h-10 w-10 shrink-0 rounded-full object-cover"><span
                                class="min-w-0 break-words font-bold leading-5 text-slate-900"><?= htmlspecialchars($displayName) ?></span></div>
                    </td>
                    <?php else: ?>
                    <td class="<?= $isArchivedView ? 'w-[20%]' : 'whitespace-nowrap' ?> min-w-0 px-3 py-4 lg:px-5">
                        <div class="flex min-w-0 items-center gap-3"><img src="../<?= htmlspecialchars($row['IMAGE_PATH']) ?>"
                                alt="" class="h-10 w-10 shrink-0 rounded-full object-cover"><span
                                class="min-w-0 break-words font-bold text-slate-900"><?= htmlspecialchars($displayName) ?></span><?php if (!$isArchivedView && !$isRetentionView && isset($honorStudentIds[trim((string) $row['STUDENT_ID'])])): ?><span class="shrink-0 rounded-full bg-violet-100 px-2 py-1 text-[10px] font-black uppercase tracking-wide text-violet-800">Honor</span><?php endif; ?></div>
                    </td>
                    <td class="<?= $isArchivedView ? 'w-[12%] break-all' : 'whitespace-nowrap' ?> min-w-0 px-3 py-4 text-slate-600 lg:px-5"><?= htmlspecialchars($row['STUDENT_ID']) ?></td>
                    <?php endif; ?>
                    <td class="whitespace-nowrap px-3 py-4 lg:px-5"><span
                            class="inline-flex whitespace-nowrap rounded-full bg-violet-50 px-3 py-1 font-bold text-violet-700">Grade
                            <?= htmlspecialchars($row['GRADE'] ?? '—') ?></span></td>
                    <td class="whitespace-nowrap px-3 py-4 lg:px-5"><span
                            class="rounded-full bg-blue-50 px-3 py-1 font-bold text-blue-700"><?= htmlspecialchars($row['SECTION'] ?: 'Unassigned') ?></span>
                    </td>
                    <?php if ($isRetentionView): ?>
                    <td class="px-5 py-4 text-sm text-slate-700">
                        <p class="font-semibold"><?= htmlspecialchars((string) ($row['REQUESTED_AT'] ?? '')) ?></p>
                        <p class="mt-1 text-xs text-slate-500">Teacher retention request</p>
                    </td>
                    <td class="px-5 py-4 text-sm text-slate-700">
                        <p class="max-w-sm break-words font-semibold"><?= htmlspecialchars((string) ($row['REQUEST_REASON'] ?? 'No reason supplied.')) ?></p>
                    </td>
                    <td class="px-3 py-4">
                        <div class="flex min-w-[8.5rem] flex-col items-stretch gap-2">
                            <button type="button" data-retention-review data-action="approve"
                                data-student-id="<?= htmlspecialchars($row['STUDENT_ID'], ENT_QUOTES) ?>"
                                data-student-name="<?= htmlspecialchars($displayName, ENT_QUOTES) ?>"
                                class="rounded-full bg-rose-600 px-3 py-1.5 text-xs font-bold text-white transition hover:bg-rose-700">Mark retained</button>
                            <button type="button" data-retention-review data-action="decline"
                                data-student-id="<?= htmlspecialchars($row['STUDENT_ID'], ENT_QUOTES) ?>"
                                data-student-name="<?= htmlspecialchars($displayName, ENT_QUOTES) ?>"
                                class="inline-flex h-8 items-center justify-center rounded-full border border-slate-300 bg-white px-3 text-xs font-bold text-slate-700 shadow-sm transition hover:border-rose-300 hover:bg-rose-50 hover:text-rose-700 focus:outline-none focus:ring-2 focus:ring-rose-400">Decline</button>
                        </div>
                    </td>
                    <?php elseif ($isArchivedView): ?>
                    <td class="whitespace-nowrap px-3 py-4 font-bold text-slate-700 lg:px-5"><?= (int) $row['attendance_records'] ?></td>
                    <td class="whitespace-nowrap px-3 py-4 lg:px-5"><span class="rounded-full px-3 py-1 font-bold <?= $rowStatusClass ?>"
                            title="<?= htmlspecialchars($archiveReason ?: 'Archived') ?>"><?= htmlspecialchars($rowStatus) ?></span>
                    </td>
                    <td class="min-w-0 break-words px-3 py-4 text-sm text-slate-600 lg:px-5"><?= htmlspecialchars($archiveReason ?: 'Archived') ?></td>
                    <td class="whitespace-nowrap px-3 py-4 text-right lg:px-5">
                        <div class="flex flex-col items-end gap-1">
                            <a class="btn btn-secondary inline-flex h-7 items-center justify-center rounded border border-blue-500/20 bg-blue-500/10 px-2.5 py-0 text-xs font-medium text-blue-600 transition hover:bg-blue-500/20"
                                href="archived-student-record.php?id=<?= (int) $row['ID'] ?>">Open record</a>
                            <?php if (in_array(($row['ENROLLMENT_STATUS'] ?? ''), ['Archived', 'Dropped', 'Transferred'], true)): ?>
                            <form action="restore-archived-student.php" method="post" class="inline">
                                <input type="hidden" name="csrf_token"
                                    value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                                <input type="hidden" name="id" value="<?= (int) $row['ID'] ?>">
                                <button
                                    class="btn btn-secondary inline-flex h-7 items-center justify-center rounded border border-emerald-500/20 bg-emerald-500/10 px-2.5 py-0 text-xs font-medium text-emerald-700 transition hover:bg-emerald-500/20">Restore</button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </td>
                    <?php else: ?>
                    <td class="whitespace-nowrap px-5 py-4"><span
                            class="inline-flex whitespace-nowrap rounded-full px-3 py-1 font-bold <?= $rowStatusClass ?>"><?= htmlspecialchars($rowStatus) ?></span>
                    </td>
                    <?php
                        $todayLabel = ($row['attendance_remark'] ?? '') === 'Absent' ? 'Absent' : ($row['attended_today'] ? 'Present' : 'Not recorded');
                        $todayClass = $todayLabel === 'Absent' ? 'bg-rose-50 text-rose-700' : ($todayLabel === 'Present' ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700');
                    ?>
                    <td class="whitespace-nowrap px-5 py-4"><span
                            class="inline-flex whitespace-nowrap rounded-full px-3 py-1 font-bold <?= $todayClass ?>"><?= $todayLabel ?></span></td>
                    <td class="whitespace-nowrap px-5 py-4 text-right"><a
                            class="btn btn-secondary inline-flex h-7 whitespace-nowrap items-center justify-center rounded border border-blue-500/20 bg-blue-500/10 px-2.5 py-0 text-xs font-medium text-blue-600 transition hover:bg-blue-500/20"
                            href="edit-student.php?id=<?= (int) $row['ID'] ?>">Open profile</a></td>
                    <?php endif; ?>
                </tr>
                <?php endwhile; ?>
            </tbody>
        </table>
    </div>
</div>
<?php if (!$isArchivedView && !$isRetentionView): ?>
<div id="honor-students-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-950/60 p-4" role="dialog" aria-modal="true" aria-labelledby="honor-students-title" aria-describedby="honor-students-copy">
    <form action="save-honor-students.php" method="post" style="width:min(100%, 40rem); max-height:75vh" class="flex w-full max-w-2xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl dark:bg-slate-900">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="expected_school_year" value="<?= htmlspecialchars($schoolYear, ENT_QUOTES) ?>">
        <div class="flex items-start justify-between gap-4 border-b border-slate-200 p-4 dark:border-slate-800">
            <div class="min-w-0">
                <h2 id="honor-students-title" class="text-xl font-black text-slate-900 dark:text-white">Honor Students</h2>
                <p id="honor-students-copy" class="mt-1 text-sm text-slate-500 dark:text-slate-400">Manually select honor students for <?= htmlspecialchars($schoolYear) ?>.</p>
            </div>
            <button type="button" data-honor-modal-close class="rounded-lg p-2 text-slate-400 transition hover:bg-slate-100 hover:text-slate-800 dark:hover:bg-slate-800" aria-label="Close">×</button>
        </div>
        <div class="grid gap-3 border-b border-slate-200 p-4 dark:border-slate-800 sm:grid-cols-2">
            <label for="honor-student-search" class="block text-sm font-bold text-slate-700 dark:text-slate-200">Search students
                <input id="honor-student-search" type="search" autocomplete="off" placeholder="Student name or LRN" class="field mt-2 h-11 w-full">
            </label>
            <label for="honor-grade-filter" class="block text-sm font-bold text-slate-700 dark:text-slate-200">Grade
                <select id="honor-grade-filter" class="field mt-2 h-11 w-full"><option value="">All grades</option><?php foreach ([7,8,9,10,11,12] as $honorGrade): ?><option value="<?= $honorGrade ?>">Grade <?= $honorGrade ?></option><?php endforeach; ?></select>
            </label>
            <label for="honor-section-filter" class="block text-sm font-bold text-slate-700 dark:text-slate-200">Section
                <select id="honor-section-filter" class="field h-11 w-full" disabled><option value="">All sections</option></select>
            </label>
            <div class="flex flex-wrap items-end justify-start gap-2 sm:col-span-2"><button type="button" id="select-visible-honor-students" class="btn btn-secondary h-11">Select visible</button><button type="button" id="clear-visible-honor-students" class="btn btn-secondary h-11">Clear visible</button></div>
        </div>
        <div id="honor-student-list" class="min-h-0 flex-1 space-y-2 overflow-y-auto p-4">
            <?php foreach ($honorStudents as $honorStudent):
                $honorId = trim((string) $honorStudent['STUDENT_ID']);
                $honorName = trim(($honorStudent['LAST_NAME'] ?? '') . ', ' . ($honorStudent['FIRST_NAME'] ?? '') . (!empty($honorStudent['MIDDLE_NAME']) ? ', ' . $honorStudent['MIDDLE_NAME'] : ''), ', ') ?: (string) $honorStudent['STUDENT_NAME'];
                $honorSection = trim((string) ($honorStudent['SECTION'] ?? '')) ?: 'Unassigned';
                $honorStrand = trim((string) ($honorStudent['STRAND'] ?? ''));
                $honorLocationKey = (int) $honorStudent['GRADE'] . '|' . $honorStrand . '|' . $honorSection;
            ?>
            <label data-honor-student-row data-grade="<?= (int) $honorStudent['GRADE'] ?>" data-section="<?= htmlspecialchars($honorSection, ENT_QUOTES) ?>" data-strand="<?= htmlspecialchars($honorStrand, ENT_QUOTES) ?>" data-location="<?= htmlspecialchars($honorLocationKey, ENT_QUOTES) ?>" data-search="<?= htmlspecialchars($honorName . ' ' . $honorId, ENT_QUOTES) ?>" class="flex cursor-pointer items-center gap-3 rounded-xl border border-slate-200 p-3 transition hover:border-violet-300 hover:bg-violet-50 dark:border-slate-700 dark:hover:border-violet-700 dark:hover:bg-violet-500/10">
                <input type="checkbox" name="student_ids[]" value="<?= htmlspecialchars($honorId, ENT_QUOTES) ?>" data-honor-student data-was-honor="<?= isset($honorStudentIds[$honorId]) ? 'true' : 'false' ?>" class="h-4 w-4 rounded border-slate-300 accent-violet-600" <?= isset($honorStudentIds[$honorId]) ? 'checked' : '' ?>>
                <span class="min-w-0 flex-1"><span class="block truncate font-bold text-slate-900 dark:text-white"><?= htmlspecialchars($honorName) ?></span><span class="mt-0.5 block text-xs text-slate-500 dark:text-slate-400">LRN <?= htmlspecialchars($honorId) ?> · Grade <?= (int) $honorStudent['GRADE'] ?><?= $honorStrand !== '' ? ' · ' . htmlspecialchars($honorStrand) : '' ?> · <?= htmlspecialchars($honorSection) ?></span></span>
                <?php if (isset($honorStudentIds[$honorId])): ?><span class="shrink-0 rounded-full bg-violet-100 px-2 py-1 text-xs font-black text-violet-800">Honor</span><?php endif; ?>
            </label>
            <?php endforeach; ?>
            <p id="honor-student-empty" hidden class="rounded-xl border border-dashed border-slate-300 p-6 text-center text-sm text-slate-500 dark:border-slate-700 dark:text-slate-400">No students match these filters.</p>
        </div>
        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 p-4 dark:border-slate-800">
            <p id="honor-selection-count" class="text-sm font-semibold text-slate-500" aria-live="polite">0 selected</p>
            <div class="flex gap-2"><button type="button" data-honor-modal-close class="btn btn-secondary">Cancel</button><button type="submit" class="btn btn-primary">Save honor students</button></div>
        </div>
    </form>
</div>
<?php endif; ?>
<div id="honor-removal-confirmation" style="z-index:70" class="fixed inset-0 hidden items-center justify-center bg-slate-950/60 p-4" role="dialog" aria-modal="true" aria-labelledby="honor-removal-title" aria-describedby="honor-removal-copy">
    <div class="w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl dark:bg-slate-900">
        <div class="flex items-start gap-4">
            <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-amber-100 text-xl font-black text-amber-700 dark:bg-amber-500/15 dark:text-amber-300" aria-hidden="true">!</span>
            <div class="min-w-0">
                <h2 id="honor-removal-title" class="text-lg font-black text-slate-900 dark:text-white">Remove honor designation?</h2>
                <p id="honor-removal-copy" class="mt-1 text-sm leading-6 text-slate-600 dark:text-slate-300">The unselected student will be removed from this school year's honor list. You can select them again later.</p>
            </div>
        </div>
        <p id="honor-removal-count" class="mt-4 text-sm font-semibold text-slate-500" aria-live="polite"></p>
        <div class="mt-6 flex justify-end gap-3">
            <button type="button" id="cancel-honor-removal" class="btn btn-secondary">Keep honor selection</button>
            <button type="button" id="confirm-honor-removal" class="btn bg-rose-600 text-white hover:bg-rose-700">Remove selection</button>
        </div>
    </div>
</div>
<div id="student-subjects-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-950/60 p-5" role="dialog" aria-modal="true" aria-labelledby="student-subjects-title" aria-describedby="student-subjects-copy">
    <div class="w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl dark:bg-slate-900">
        <div class="flex items-start justify-between gap-4">
            <div>
                <h2 id="student-subjects-title" class="text-xl font-black text-slate-900 dark:text-white">Junior High subjects</h2>
                <p id="student-subjects-copy" class="mt-1 text-sm text-slate-500 dark:text-slate-400"></p>
            </div>
            <button type="button" data-student-subjects-close class="rounded-lg p-2 text-slate-400 transition hover:bg-slate-100 hover:text-slate-800 dark:hover:bg-slate-800" aria-label="Close">×</button>
        </div>
        <ul id="student-subjects-list" class="mt-5 grid grid-cols-2 gap-2 text-sm"></ul>
        <div class="mt-6 flex justify-end"><button type="button" data-student-subjects-close class="btn btn-secondary">Close</button></div>
    </div>
</div>
<?php if ($isRetentionView): ?>
<div id="retention-evidence-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-950/60 p-5" role="dialog" aria-modal="true" aria-labelledby="retention-evidence-title" aria-describedby="retention-evidence-copy">
    <div class="w-full max-w-lg rounded-2xl bg-white p-6 shadow-2xl dark:bg-slate-900">
        <div class="flex items-start justify-between gap-4">
            <div>
                <h2 id="retention-evidence-title" class="text-xl font-black text-slate-900 dark:text-white">Consistently failed subjects</h2>
                <p id="retention-evidence-copy" class="mt-1 text-sm text-slate-500 dark:text-slate-400"></p>
            </div>
            <button type="button" data-retention-evidence-close class="rounded-lg p-2 text-slate-400 transition hover:bg-slate-100 hover:text-slate-800 dark:hover:bg-slate-800" aria-label="Close">×</button>
        </div>
        <div id="retention-evidence-list" class="mt-5 space-y-3"></div>
        <div class="mt-6 flex justify-end"><button type="button" data-retention-evidence-close class="btn btn-secondary">Close</button></div>
    </div>
</div>
<div id="retention-review-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-950/60 p-5" role="dialog" aria-modal="true" aria-labelledby="retention-review-title" aria-describedby="retention-review-copy">
    <form id="retention-review-form" action="review-retention.php" method="post" class="w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl dark:bg-slate-900">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="student_id" id="retention-review-student-id">
        <input type="hidden" name="action" id="retention-review-action">
        <div class="flex items-start justify-between gap-4">
            <div>
                <h2 id="retention-review-title" class="text-xl font-black text-slate-900 dark:text-white">Confirm retention decision</h2>
                <p id="retention-review-copy" class="mt-1 text-sm text-slate-500 dark:text-slate-400"></p>
            </div>
            <button type="button" data-retention-review-close class="rounded-lg p-2 text-slate-400 transition hover:bg-slate-100 hover:text-slate-800 dark:hover:bg-slate-800" aria-label="Close">×</button>
        </div>
        <p id="retention-review-student-name" class="mt-5 rounded-xl bg-slate-50 px-4 py-3 text-sm font-bold text-slate-800 dark:bg-slate-800 dark:text-slate-100"></p>
        <p class="mt-3 text-xs leading-5 text-slate-500 dark:text-slate-400">This decision is recorded with your administrator account and can be reviewed in the student’s retention history.</p>
        <div class="mt-6 flex flex-wrap justify-end gap-3">
            <button type="button" data-retention-review-close class="btn btn-secondary">Cancel</button>
            <button id="retention-review-confirm" class="btn btn-primary">Confirm</button>
        </div>
    </form>
</div>
<?php endif; ?>
<script src="../js/capsule-control.js?v=3"></script>
<script src="../js/student-pagination.js?v=20"></script>
<?php if (!$isArchivedView && !$isRetentionView): ?>
<script>
(() => {
    const modal = document.getElementById('honor-students-modal');
    const openButton = document.getElementById('open-honor-students');
    const search = document.getElementById('honor-student-search');
    const grade = document.getElementById('honor-grade-filter');
    const section = document.getElementById('honor-section-filter');
    const count = document.getElementById('honor-selection-count');
    const empty = document.getElementById('honor-student-empty');
    const rows = Array.from(modal?.querySelectorAll('[data-honor-student-row]') || []);
    const checkboxes = () => rows.map(row => row.querySelector('[data-honor-student]')).filter(Boolean);
    const honorForm = modal?.querySelector('form');
    const removalModal = document.getElementById('honor-removal-confirmation');
    const removalCount = document.getElementById('honor-removal-count');
    const cancelRemoval = document.getElementById('cancel-honor-removal');
    const confirmRemoval = document.getElementById('confirm-honor-removal');
    let removalConfirmed = false;
    let removalCountValue = 0;
    let pendingRemovalInputs = [];
    let returnFocus = null;

    const updateCount = () => {
        const selected = checkboxes().filter(input => input.checked).length;
        if (count) count.textContent = `${selected} selected`;
    };
    const filterRows = () => {
        const query = (search?.value || '').trim().toLocaleLowerCase();
        const selectedGrade = grade?.value || '';
        const selectedLocation = section?.value || '';
        let visible = 0;
        rows.forEach(row => {
            const matchesSearch = !query || (row.dataset.search || '').toLocaleLowerCase().includes(query);
            const matchesGrade = !selectedGrade || row.dataset.grade === selectedGrade;
            const matchesSection = !selectedLocation || row.dataset.location === selectedLocation;
            const hidden = !matchesSearch || !matchesGrade || !matchesSection;
            row.hidden = hidden;
            row.classList.toggle('hidden', hidden);
            if (!hidden) visible++;
        });
        if (empty) empty.hidden = visible > 0;
    };
    const updateSections = () => {
        if (!section) return;
        const selectedGrade = grade?.value || '';
        const previous = section.value;
        section.replaceChildren(new Option('All sections', ''));
        section.disabled = !selectedGrade;
        if (selectedGrade) {
            const locations = new Map();
            rows.filter(row => row.dataset.grade === selectedGrade).forEach(row => {
                const location = row.dataset.location || '';
                if (!locations.has(location)) {
                    const sectionName = row.dataset.section || 'Unassigned';
                    const strandName = row.dataset.strand || '';
                    locations.set(location, strandName ? `${sectionName} · ${strandName}` : sectionName);
                }
            });
            Array.from(locations.entries()).sort((a, b) => a[1].localeCompare(b[1])).forEach(([value, label]) => {
                section.add(new Option(label, value));
            });
            if (locations.has(previous)) section.value = previous;
        }
        filterRows();
    };
    const closeModal = () => {
        modal?.classList.add('hidden');
        modal?.classList.remove('flex');
        checkboxes().forEach(input => { input.checked = input.dataset.wasHonor === 'true'; });
        updateCount();
        returnFocus?.focus();
    };

    openButton?.addEventListener('click', () => {
        returnFocus = openButton;
        if (search) search.value = '';
        if (grade) grade.value = '';
        updateSections();
        updateCount();
        modal?.classList.remove('hidden');
        modal?.classList.add('flex');
        search?.focus();
    });
    grade?.addEventListener('change', updateSections);
    section?.addEventListener('change', filterRows);
    search?.addEventListener('input', filterRows);
    modal?.querySelectorAll('[data-honor-modal-close]').forEach(button => button.addEventListener('click', closeModal));
    modal?.addEventListener('click', event => { if (event.target === modal) closeModal(); });
    modal?.addEventListener('change', event => {
        if (event.target.matches('[data-honor-student]')) updateCount();
    });
    document.getElementById('select-visible-honor-students')?.addEventListener('click', () => {
        rows.filter(row => !row.hidden).forEach(row => {
            const input = row.querySelector('[data-honor-student]');
            if (input) input.checked = true;
        });
        updateCount();
    });
    document.getElementById('clear-visible-honor-students')?.addEventListener('click', () => {
        rows.filter(row => !row.hidden).forEach(row => {
            const input = row.querySelector('[data-honor-student]');
            if (input) input.checked = false;
        });
        updateCount();
    });
    const closeRemovalModal = (restorePending = true) => {
        removalModal?.classList.add('hidden');
        removalModal?.classList.remove('flex');
        if (restorePending) {
            pendingRemovalInputs.forEach(input => { input.checked = true; });
            pendingRemovalInputs = [];
            updateCount();
        }
        document.getElementById('open-honor-students')?.focus();
    };
    honorForm?.addEventListener('submit', event => {
        if (removalConfirmed) { removalConfirmed = false; return; }
        pendingRemovalInputs = checkboxes().filter(input => input.dataset.wasHonor === 'true' && !input.checked);
        removalCountValue = pendingRemovalInputs.length;
        if (!removalCountValue) return;
        event.preventDefault();
        if (removalCount) removalCount.textContent = `${removalCountValue} existing honor designation${removalCountValue === 1 ? '' : 's'} will be removed.`;
        removalModal?.classList.remove('hidden');
        removalModal?.classList.add('flex');
        cancelRemoval?.focus();
    });
    cancelRemoval?.addEventListener('click', closeRemovalModal);
    removalModal?.addEventListener('click', event => { if (event.target === removalModal) closeRemovalModal(); });
    confirmRemoval?.addEventListener('click', () => {
        removalConfirmed = true;
        closeRemovalModal(false);
        honorForm?.requestSubmit();
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && modal && !modal.classList.contains('hidden')) closeModal();
        if (event.key === 'Escape' && removalModal && !removalModal.classList.contains('hidden')) closeRemovalModal();
    });
    updateCount();
})();
</script>
<?php endif; ?>
<script>
(() => {
    const modal = document.getElementById('student-subjects-modal');
    const title = document.getElementById('student-subjects-title');
    const copy = document.getElementById('student-subjects-copy');
    const list = document.getElementById('student-subjects-list');
    const subjects = [];
    let trigger = null;
    const closeModal = () => {
        modal?.classList.add('hidden');
        modal?.classList.remove('flex');
        trigger?.focus();
    };
    const openModal = button => {
        trigger = button;
        const grade = Number(button.dataset.grade || 0);
        const name = button.dataset.studentName || 'Student';
        list.replaceChildren();
        if (grade >= 7 && grade <= 10) {
            title.textContent = 'Junior High subjects';
            copy.textContent = `${name} · Grade ${grade} · Current eight-subject curriculum`;
            subjects.forEach(subject => {
                const item = document.createElement('li');
                item.className = 'rounded-xl bg-blue-50 px-3 py-2 font-semibold text-blue-900 dark:bg-blue-500/10 dark:text-blue-100';
                item.textContent = subject;
                list.appendChild(item);
            });
        } else {
            title.textContent = 'Senior High subjects';
            copy.textContent = `${name} · Grade ${grade}`;
            const item = document.createElement('li');
            item.className = 'col-span-2 rounded-xl bg-amber-50 px-3 py-3 text-sm font-semibold text-amber-900 dark:bg-amber-500/10 dark:text-amber-100';
            item.textContent = 'Strand-specific subjects will be configured later.';
            list.appendChild(item);
        }
        modal.classList.remove('hidden');
        modal.classList.add('flex');
        modal.querySelector('[data-student-subjects-close]')?.focus();
    };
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
})();
</script>
<?php if ($isRetentionView): ?>
<script>
(() => {
    const modal = document.getElementById('retention-review-modal');
    const form = document.getElementById('retention-review-form');
    const studentId = document.getElementById('retention-review-student-id');
    const action = document.getElementById('retention-review-action');
    const studentName = document.getElementById('retention-review-student-name');
    const copy = document.getElementById('retention-review-copy');
    const confirm = document.getElementById('retention-review-confirm');
    let trigger = null;
    const closeModal = () => {
        modal?.classList.add('hidden');
        modal?.classList.remove('flex');
        trigger?.focus();
    };
    document.querySelectorAll('[data-retention-review]').forEach(button => button.addEventListener('click', () => {
        trigger = button;
        const approved = button.dataset.action === 'approve';
        studentId.value = button.dataset.studentId || '';
        action.value = approved ? 'approve' : 'decline';
        studentName.textContent = button.dataset.studentName || 'Selected student';
        copy.textContent = approved
            ? 'Mark this student as retained for the current grade?'
            : 'Decline this retention request and keep the student on the normal rollover decision.';
        confirm.textContent = approved ? 'Confirm retained' : 'Confirm decline';
        confirm.className = approved ? 'btn btn-danger' : 'btn btn-primary';
        modal.classList.remove('hidden');
        modal.classList.add('flex');
        confirm.focus();
    }));
    modal?.querySelectorAll('[data-retention-review-close]').forEach(button => button.addEventListener('click', closeModal));
    modal?.addEventListener('click', event => { if (event.target === modal) closeModal(); });
    document.addEventListener('keydown', event => { if (event.key === 'Escape' && modal && !modal.classList.contains('hidden')) closeModal(); });

    const evidenceModal = document.getElementById('retention-evidence-modal');
    const evidenceCopy = document.getElementById('retention-evidence-copy');
    const evidenceList = document.getElementById('retention-evidence-list');
    let evidenceTrigger = null;
    const closeEvidenceModal = () => {
        evidenceModal?.classList.add('hidden');
        evidenceModal?.classList.remove('flex');
        evidenceTrigger?.focus();
    };
    const gradeLabel = (label, value) => {
        const item = document.createElement('span');
        item.className = 'rounded-lg bg-rose-100 px-2 py-1 text-xs font-bold text-rose-700 dark:bg-rose-500/15 dark:text-rose-300';
        item.textContent = `${label} ${value}`;
        return item;
    };
    const finalAverage = subject => {
        const grades = [subject.q1, subject.q2, subject.q3, subject.q4].map(Number);
        return grades.every(Number.isFinite)
            ? (grades.reduce((total, grade) => total + grade, 0) / grades.length).toFixed(2)
            : '—';
    };
    document.querySelectorAll('[data-retention-evidence]').forEach(button => button.addEventListener('click', () => {
        evidenceTrigger = button;
        let subjects = [];
        try { subjects = JSON.parse(button.dataset.failedSubjects || '[]'); } catch (_) { subjects = []; }
        evidenceCopy.textContent = `${button.dataset.studentName || 'Student'} · Failed in all four quarters`;
        evidenceList.replaceChildren();
        subjects.forEach(subject => {
            const card = document.createElement('article');
            card.className = 'rounded-xl border border-rose-200 bg-rose-50 p-4 dark:border-rose-900/60 dark:bg-rose-950/25';
            const heading = document.createElement('p');
            heading.className = 'font-black text-rose-900 dark:text-rose-100';
            heading.textContent = subject.subject || 'Failed subject';
            const grades = document.createElement('div');
            grades.className = 'mt-3 flex flex-wrap gap-2';
            grades.append(
                gradeLabel('Q1', subject.q1), gradeLabel('Q2', subject.q2),
                gradeLabel('Q3', subject.q3), gradeLabel('Q4', subject.q4),
                gradeLabel('Final', finalAverage(subject)),
            );
            card.append(heading, grades);
            evidenceList.appendChild(card);
        });
        if (!subjects.length) {
            const empty = document.createElement('p');
            empty.className = 'rounded-xl bg-slate-50 p-4 text-sm text-slate-500 dark:bg-slate-800 dark:text-slate-300';
            empty.textContent = 'No consistent four-quarter failures are currently recorded.';
            evidenceList.appendChild(empty);
        }
        evidenceModal?.classList.remove('hidden');
        evidenceModal?.classList.add('flex');
        evidenceModal?.querySelector('[data-retention-evidence-close]')?.focus();
    }));
    evidenceModal?.querySelectorAll('[data-retention-evidence-close]').forEach(button => button.addEventListener('click', closeEvidenceModal));
    evidenceModal?.addEventListener('click', event => { if (event.target === evidenceModal) closeEvidenceModal(); });
    document.addEventListener('keydown', event => { if (event.key === 'Escape' && evidenceModal && !evidenceModal.classList.contains('hidden')) closeEvidenceModal(); });

    const queue = document.querySelector('[data-retention-pending-count]');
    if (!queue) return;
    let knownCount = Number(queue.dataset.retentionPendingCount || 0);
    window.setInterval(async () => {
        try {
            const response = await fetch('retention-pending-count.php', { credentials: 'same-origin', cache: 'no-store' });
            if (!response.ok) return;
            const payload = await response.json();
            if (Number(payload.pending) !== knownCount) window.location.reload();
        } catch (_) {
            // A temporary network error should never interrupt retention review.
        }
    }, 8000);
})();
</script>
<?php endif; ?>
<?php adminFoot(); ?>
