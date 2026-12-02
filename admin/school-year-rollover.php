<?php
require 'page-guard.php';
require_once '../config/db_conn.php';
require_once '../includes/csrf-token.php';
require_once '../includes/school-calendar-schema.php';
require_once '../includes/student-promotion-schema.php';
require_once '../includes/student-honor-schema.php';
require_once '../includes/promotion-planner.php';
require_once '../includes/promotion-review.php';
require 'components.php';

ensureStudentPromotionSchema($conn);
ensureStudentHonorSchema($conn);
ensureSchoolCalendarSchema($conn);

$activeSchoolYear=(string)$conn->query('SELECT ACTIVE_SCHOOL_YEAR FROM school_year_settings WHERE ID=1')->fetch_assoc()['ACTIVE_SCHOOL_YEAR'];
$plan=null; $context=null; $controls=[]; $sectioningSeed=random_int(1,2147483646); $choices=['outcomes'=>[],'archive_reasons'=>[],'strand_choices'=>[],'honor_sections'=>[]]; $error='';
try {
    $context=promotionContext($conn,$activeSchoolYear);
    $controls=promotionDefaultTargets($context['students']);
    if ((string) ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'],(string)($_POST['csrf_token'] ?? ''))) throw new RuntimeException('The preview request expired. Refresh this page.');
        if (!is_array($_POST['plans'] ?? null)) throw new RuntimeException('Choose valid promotion targets.');
        $postedSeed = filter_var($_POST['sectioning_seed'] ?? null, FILTER_VALIDATE_INT);
        if ($postedSeed === false || $postedSeed === null || $postedSeed < 1 || $postedSeed > 2147483646) throw new RuntimeException('The sectioning preview expired. Refresh and review the rollover again.');
        $sectioningSeed = $postedSeed;
        promotionValidatedTargets($_POST['plans']);
        $controls=$_POST['plans'];
        // Empty "automatic outcome" select values are not choices. Keeping
        // them in this preview but omitting them from the confirmation form
        // produced a different fingerprint even when nothing changed.
        if (is_array($_POST['outcomes'] ?? null)) {
            $choices['outcomes'] = array_filter(
                $_POST['outcomes'],
                static fn($value): bool => $value === 'Retained',
            );
        }
        if (is_array($_POST['archive_reasons'] ?? null)) $choices['archive_reasons']=$_POST['archive_reasons'];
        if (is_array($_POST['strand_choices'] ?? null)) $choices['strand_choices']=$_POST['strand_choices'];
        if (is_array($_POST['honor_sections'] ?? null)) $choices['honor_sections']=$_POST['honor_sections'];
    } elseif (isset($_GET['plans'])) {
        if (!is_array($_GET['plans'])) throw new RuntimeException('Choose valid promotion targets.');
        promotionValidatedTargets($_GET['plans']);
        $controls=$_GET['plans'];
    }
    $choices['sectioning_seed'] = $sectioningSeed;
    $choices['require_grade10_strands']=true;
    $plan=buildPromotionPlan($context,promotionValidatedTargets($controls),$choices);
} catch (mysqli_sql_exception $exception) { $error='Promotion setup is unavailable. Run database/migrate_promotion_policy.php before using rollover.'; }
catch (RuntimeException $exception) { $error=$exception->getMessage(); }
$pastRolloverYears=$conn->query('SELECT DISTINCT SCHOOL_YEAR FROM student_school_history ORDER BY SCHOOL_YEAR DESC')->fetch_all(MYSQLI_ASSOC);
$previousSchoolYear = '';
if (preg_match('/^(\d{4})-(\d{4})$/', $activeSchoolYear, $schoolYearParts)) {
    $previousSchoolYear = ((int) $schoolYearParts[1] - 1) . '-' . ((int) $schoolYearParts[2] - 1);
}
$todayYear = (int) date('Y');
$todayMonth = (int) date('n');
$currentSchoolYear = $todayMonth >= 6
    ? $todayYear . '-' . ($todayYear + 1)
    : ($todayYear - 1) . '-' . $todayYear;
$canUndoRollover = $pastRolloverYears && $activeSchoolYear !== $currentSchoolYear;
$summary=$plan['summary'] ?? [];
$scheduleOpen = (string) ($_GET['view'] ?? '') === 'schedule';
$calendarRangeStart = date('Y-m-d', strtotime('-2 months'));
$calendarRangeEnd = date('Y-m-d', strtotime('+10 months'));
$calendarEntries = schoolCalendarEntries($conn, $calendarRangeStart, $calendarRangeEnd);
$calendarToday = date('Y-m-d');
$calendarTodayInfo = schoolDayInfo($conn, $calendarToday);
// Default the Saturday-class picker to the upcoming Saturday so the save
// button does not immediately trip the Saturday-only rule.
$calendarSaturday = date('Y-m-d', strtotime($calendarToday) + ((6 - (int) date('N', strtotime($calendarToday)) + 7) % 7) * 86400);
$calendarMonth = trim((string) ($_GET['calendar_month'] ?? date('Y-m')));
if (!preg_match('/^\d{4}-\d{2}$/', $calendarMonth)) $calendarMonth = date('Y-m');
$calendarMonthStart = $calendarMonth . '-01';
$calendarMonthEnd = date('Y-m-t', strtotime($calendarMonthStart));
$calendarMonthEntries = schoolCalendarEntries($conn, $calendarMonthStart, $calendarMonthEnd);
$calendarMonthMap = [];
foreach ($calendarMonthEntries as $entry) $calendarMonthMap[(string) $entry['CALENDAR_DATE']] = $entry;
$calendarGridStart = date('Y-m-d', strtotime('monday this week', strtotime($calendarMonthStart)));
$calendarGridEnd = date('Y-m-d', strtotime('sunday this week', strtotime($calendarMonthEnd)));
adminHead($scheduleOpen ? 'Schedule & holidays' : 'School year rollover');
adminSidebar(
    'rollover',
    $scheduleOpen ? 'Schedule & holidays' : 'End-of-school-year rollover',
    $scheduleOpen
        ? 'Configure attendance dates, holidays, suspensions, and school breaks.'
        : 'Review completed grades, honor qualification and balanced section assignments before confirming.',
);
$escape=static fn($value): string=>htmlspecialchars((string)$value,ENT_QUOTES);
?>
<style>
    .step-nav-btn {
        display: inline-flex;
        flex-direction: column;
        align-items: center;
        gap: 0.25rem;
        border-radius: 0.75rem;
        border: 1px solid #cbd5e1;
        background: #fff;
        color: #64748b;
        padding: 0.75rem 1rem;
        font-size: 0.875rem;
        font-weight: 700;
        text-align: center;
        transition: background-color .15s, border-color .15s, color .15s;
        cursor: pointer;
    }
    .step-nav-btn:hover {
        background: #f1f5f9;
        border-color: #94a3b8;
    }
    .step-nav-btn[aria-current="step"] {
        background: var(--maruhat-blue, #1f4f91);
        border-color: var(--maruhat-blue, #1f4f91);
        color: #fff;
        box-shadow: 0 1px 2px rgb(15 23 42 / .12);
    }
    .step-nav-btn[aria-current="step"] .step-nav-label {
        color: #fff;
    }
    .step-nav-btn[aria-current="step"] .step-nav-description {
        color: rgba(255,255,255,.85);
    }
    [data-theme="dark"] #sticky-step-nav {
        background: rgb(15 23 42 / .95);
        border-color: #334155;
    }
    [data-theme="dark"] .step-nav-btn {
        background: #1e293b;
        border-color: #475569;
        color: #cbd5e1;
    }
    [data-theme="dark"] .step-nav-btn:hover {
        background: #334155;
        border-color: #64748b;
    }
    [data-theme="dark"] .step-nav-btn .step-nav-label {
        color: #f8fafc;
    }
    [data-theme="dark"] .step-nav-btn .step-nav-description {
        color: #cbd5e1;
    }
    [data-theme="dark"] .step-nav-btn[aria-current="step"] {
        background: var(--maruhat-blue, #1f4f91);
        border-color: var(--maruhat-blue, #1f4f91);
    }
    .no-scrollbar {
        -ms-overflow-style: none;
        scrollbar-width: none;
    }
    .no-scrollbar::-webkit-scrollbar {
        display: none;
    }
    .section-chevron {
        transition: transform .25s ease;
    }
    .section-accordion-trigger[aria-expanded="true"] .section-chevron {
        transform: rotate(180deg);
    }
    .section-accordion-panel:not(.hidden) {
        animation: section-accordion-in .2s ease-out;
    }
    @keyframes section-accordion-in {
        from { opacity: 0; transform: translateY(-4px); }
        to { opacity: 1; transform: translateY(0); }
    }
    @media (prefers-reduced-motion: reduce) {
        .section-chevron { transition: none; }
        .section-accordion-panel:not(.hidden) { animation: none; }
    }
    .schedule-toggle-active {
        border-color: #2563eb !important;
        color: #fff !important;
        background: #2563eb !important;
        box-shadow: 0 4px 12px rgb(37 99 235 / .28);
    }
    .schedule-toggle-active svg { color: #fff !important; }
    .school-break-trigger {
        transition: transform .18s ease, background-color .18s ease, box-shadow .18s ease;
    }
    .school-break-trigger:hover {
        transform: translateY(-2px);
        background: #6d28d9 !important;
        box-shadow: 0 10px 22px rgb(91 33 182 / .38);
    }
    .school-break-trigger:active {
        transform: translateY(1px) scale(.98);
        background: #5b21b6 !important;
        box-shadow: 0 2px 7px rgb(91 33 182 / .32);
    }
    /* Explicit amber outline so the Saturday/remedial save control always
       reads as a button, even when the compiled utility classes are absent. */
    .grade-schedule-save {
        border: 2px solid #92400e;
        background-color: #d97706;
        color: #fff;
        font-weight: 700;
        box-shadow: 0 2px 6px rgb(146 64 14 / .25);
    }
    .grade-schedule-save:hover {
        background-color: #b45309;
        border-color: #78350f;
    }
    .grade-schedule-save:focus-visible {
        outline: 2px solid #f59e0b;
        outline-offset: 2px;
    }
    [data-theme="dark"] .grade-schedule-save {
        border-color: #fbbf24;
        background-color: #b45309;
    }
    [data-theme="dark"] .grade-schedule-save:hover {
        background-color: #92400e;
        border-color: #fcd34d;
    }
</style>
<?php

// Step 1 is an advisory-class roster: every enrolled student appears under
// their current Grade -> Section, whether or not a final grade exists.
$advisoryGroups = [];
$manualHonorLookup = array_fill_keys(array_map('strval', $context['manual_honor_ids'] ?? []), true);
$promoted = []; $pendingStrand = []; $grade10Review = []; $honor = []; $regular = []; $retained = []; $remedial = []; $graduated = [];
$transferred = []; $dropped = []; $expelled = [];
if ($plan) {
    foreach ($plan['students'] as $id => $record) {
        $student = $record['student']; $standing = $record['standing'];
        $grade = (int) $student['GRADE'];
        $strand = (string) $student['STRAND'];
        $section = trim((string) $student['SECTION']) ?: 'Unassigned section';
        $sectionLabel = $section . ($strand !== '' ? ' | ' . $strand : '');
        $advisoryGroups[$grade][$sectionLabel][(string) $id] = $record;
        if ($grade === 10) $grade10Review[$id] = $record;

        if ($standing['decision'] === 'Retained') {
            $retained[$id] = $record;
            continue;
        }
        if ($standing['decision'] === 'Pending strand selection') {
            $pendingStrand[$id] = $record;
            continue;
        }
        if ($grade === 12) {
            $graduated[$id] = $record;
            continue;
        }
        $promoted[$id] = $record;
        if ($standing['decision'] === 'Summer Class / Remedial') $remedial[$id] = $record;
        if (isset($manualHonorLookup[(string) $id])) { $honor[$id] = $record; }
        else { $regular[$id] = $record; }
    }
    ksort($advisoryGroups, SORT_NUMERIC);
    foreach ($advisoryGroups as &$gradeSections) {
        ksort($gradeSections, SORT_NATURAL | SORT_FLAG_CASE);
        foreach ($gradeSections as &$roster) ksort($roster, SORT_NATURAL | SORT_FLAG_CASE);
        unset($roster);
    }
    unset($gradeSections);
    foreach ($plan['archives'] as $id => $record) {
        if (($record['reason'] ?? '') === 'Transferred') $transferred[$id] = $record;
        if (($record['reason'] ?? '') === 'Dropped') $dropped[$id] = $record;
        if (($record['reason'] ?? '') === 'Expelled' || ($record['reason'] ?? '') === 'Kickout') $expelled[$id] = $record;
    }
}

$grade10Pending = 0;
$grade10Retained = 0;
$grade10StrandCandidates = [];
$grade10Sections = [];
foreach ($grade10Review as $grade10Record) {
    $grade10Decision = (string) ($grade10Record['standing']['decision'] ?? '');
    if ($grade10Decision === 'Pending strand selection') $grade10Pending++;
    if ($grade10Decision === 'Retained') $grade10Retained++;
    if ($grade10Decision !== 'Retained') {
        $candidate = $grade10Record['student'];
        $candidateId = (string) ($candidate['STUDENT_ID'] ?? '');
        if ($candidateId !== '') {
            $grade10StrandCandidates[$candidateId] = $grade10Record;
            $candidateSection = trim((string) ($candidate['SECTION'] ?? '')) ?: 'Unassigned section';
            $grade10Sections[$candidateSection] = true;
        }
    }
}
$grade10SectionNames = array_keys($grade10Sections);
natcasesort($grade10SectionNames);
$grade10Ready = max(0, count($grade10Review) - $grade10Pending - $grade10Retained);

// Honor designations are saved for the active school year. They only affect
// next-year placements when rollover is confirmed. Gather destinations with
// designated learners so the administrator can pick the exact honor section.
$honorSectionReviews = [];
if ($plan && $manualHonorLookup) {
    foreach ($plan['destinations'] as $destinationKey => $destination) {
        $designatedIds = [];
        foreach ($destination['groups'] ?? [] as $group) foreach ($group['students'] ?? [] as $studentId) {
            if (isset($manualHonorLookup[(string) $studentId])) $designatedIds[] = (string) $studentId;
        }
        if (!$designatedIds) continue;
        $options = array_values(array_filter($context['sections'], static fn(array $section): bool =>
            (int) ($section['IS_ACTIVE'] ?? 0) === 1
            && (int) $section['GRADE'] === (int) $destination['grade']
            && (string) $section['STRAND'] === (string) $destination['strand']));
        $defaultId = (int) ($destination['honor_section']['SECTION_ID'] ?? 0);
        $selectedId = (int) ($choices['honor_sections'][$destinationKey] ?? $defaultId);
        if ($options && !in_array($selectedId, array_map(static fn(array $section): int => (int) $section['SECTION_ID'], $options), true)) $selectedId = $defaultId;
        $honorSectionReviews[$destinationKey] = ['grade'=>(int)$destination['grade'],'strand'=>(string)$destination['strand'],
            'count'=>count($designatedIds),'options'=>$options,'selected'=>$selectedId];
    }
}

// The dedicated advisory mapping is authoritative for rollover display.
$sectionAdvisers = [];
if ($plan) {
    $adviserRows = $conn->prepare(
        "SELECT s.GRADE,s.STRAND,s.SECTION,t.TEACHER_NAME
           FROM teacher_advisory_assignments aa
           JOIN sections s ON s.SECTION_ID=aa.SECTION_ID
           JOIN teachers t ON t.TEACHER_ID=aa.TEACHER_ID AND t.TEACHER_STATUS='Active'
          WHERE aa.SCHOOL_YEAR=? AND aa.RELEASED_AT IS NULL",
    );
    $adviserRows->bind_param('s', $activeSchoolYear);
    $adviserRows->execute();
    foreach ($adviserRows->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $key = (int) $row['GRADE'].'|'.$row['STRAND'].'|'.$row['SECTION'];
        $sectionAdvisers[$key] = (string) $row['TEACHER_NAME'];
    }
}
?>
<section class="card card-body w-full flex-1 px-4 sm:px-6 lg:px-8">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <h2 id="school-year-page-title" class="text-2xl font-black text-slate-900 dark:text-white"><?= $scheduleOpen ? 'Schedule &amp; Holidays' : 'End-of-School-Year Rollover' ?></h2>
            <div class="mt-2 flex flex-wrap items-center gap-2">
                <span class="rounded-full border border-blue-500/20 bg-blue-500/10 px-3 py-1 text-xs font-bold text-blue-700 dark:text-blue-300">Active school year: <?= $escape($activeSchoolYear) ?></span>
                <p id="school-year-page-copy" class="text-sm text-slate-500"><?= $scheduleOpen ? 'Configure attendance dates, holidays, suspensions, and school breaks.' : 'Review Grade 10 strand choices, then confirm the next school year. Nothing changes until an administrator confirms Step 2.' ?></p>
            </div>
        </div>
        <button type="button" id="toggle-schedule-btn" aria-controls="schedule-panel" aria-expanded="<?= $scheduleOpen ? 'true' : 'false' ?>" class="btn btn-secondary inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-bold shadow-sm hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-800<?= $scheduleOpen ? ' schedule-toggle-active hidden' : '' ?>">
            <svg class="h-5 w-5 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 002-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/>
            </svg>
            <span>Schedule &amp; Holidays</span>
        </button>
        <button type="button" id="back-to-school-year" class="btn btn-secondary<?= $scheduleOpen ? '' : ' hidden' ?>">&larr; Back to School Year</button>
    </div>

    <section id="schedule-panel" class="mt-5 rounded-2xl border border-slate-200 bg-slate-50/70 p-5 dark:border-slate-800 dark:bg-slate-900/60" <?= $scheduleOpen ? '' : 'hidden' ?> aria-label="School calendar and holiday schedule">
        <div class="flex flex-col gap-3 border-b border-slate-200 pb-5 dark:border-slate-800 sm:flex-row sm:items-start sm:justify-between">
            <div>
                <h3 class="text-xl font-black text-slate-900 dark:text-white">School Calendar &amp; Holiday Schedule</h3>
                <p class="mt-1 text-sm text-slate-500">Attendance follows this calendar. Unset dates follow the Monday–Friday school-day default; weekends are non-school days.</p>
            </div>
            <div class="flex shrink-0 flex-wrap items-center gap-3">
                <p class="text-sm font-bold text-slate-700 dark:text-slate-200">Today, <?= $escape(date('F j, Y')) ?>:
                    <span class="ml-1 rounded-full bg-blue-50 px-3 py-1 text-xs font-bold text-blue-700 dark:bg-blue-900/30 dark:text-blue-300"><?= $escape(schoolCalendarTypeLabel($calendarTodayInfo['type'])) ?></span>
                </p>
            </div>
        </div>

        <section class="mt-5 rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-700 dark:bg-slate-900" aria-label="Monthly school calendar">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div><h4 class="font-black text-slate-900 dark:text-white">Calendar view</h4><p class="mt-1 text-sm text-slate-500">School days, holidays, suspensions, and configured breaks.</p></div>
                <form method="get" class="flex items-end gap-2">
                    <input type="hidden" name="view" value="schedule">
                    <label class="text-sm font-bold text-slate-700 dark:text-slate-200">Month
                        <input type="month" name="calendar_month" value="<?= $escape($calendarMonth) ?>" onchange="this.form.submit()" class="ml-2 rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-900">
                    </label>
                </form>
            </div>
            <div class="mt-4 grid grid-cols-7 gap-1 text-center text-xs font-black uppercase tracking-wide text-slate-500">
                <?php foreach (['Mon','Tue','Wed','Thu','Fri','Sat','Sun'] as $dayName): ?><div class="py-2"><?= $dayName ?></div><?php endforeach; ?>
            </div>
            <div class="grid grid-cols-7 gap-1">
                <?php for ($cursor = $calendarGridStart; $cursor <= $calendarGridEnd; $cursor = date('Y-m-d', strtotime($cursor . ' +1 day'))):
                    $entry = $calendarMonthMap[$cursor] ?? null;
                    $isCurrentMonth = substr($cursor, 0, 7) === $calendarMonth;
                    $weekday = (int) date('N', strtotime($cursor));
                    $type = (string) ($entry['DAY_TYPE'] ?? ($weekday <= 5 ? 'school' : 'weekend'));
                    $label = (string) ($entry['LABEL'] ?? '');
                    $scopeLabel = $entry ? schoolCalendarGradeScopeLabel($entry) : 'All grades';
                    $dayClass = match ($type) {
                        'holiday' => 'border-rose-200 bg-rose-50 text-rose-800',
                        'suspension', 'vacation' => 'border-violet-200 bg-violet-50 text-violet-800',
                        'special' => 'border-amber-200 bg-amber-50 text-amber-800',
                        'weekend' => 'border-slate-200 bg-slate-50 text-slate-400',
                        default => 'border-emerald-200 bg-emerald-50 text-emerald-800',
                    };
                ?>
                <div class="min-h-20 rounded-lg border p-2 text-left <?= $dayClass ?> <?= $isCurrentMonth ? '' : 'opacity-40' ?> <?= $cursor === $calendarToday ? 'ring-2 ring-blue-500' : '' ?>" title="<?= $escape(($label ?: schoolCalendarTypeLabel($type)) . ($entry && $scopeLabel !== 'All grades' ? ' — ' . $scopeLabel : '')) ?>">
                    <p class="font-black"><?= (int) date('j', strtotime($cursor)) ?></p>
                    <p class="mt-1 truncate text-[10px] font-bold"><?= $escape($label ?: schoolCalendarTypeLabel($type)) ?></p>
                    <?php if ($entry && $scopeLabel !== 'All grades'): ?><p class="truncate text-[9px] font-semibold opacity-80"><?= $escape($scopeLabel) ?></p><?php endif; ?>
                </div>
                <?php endfor; ?>
            </div>
        </section>

        <div class="mt-5 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-violet-200 bg-violet-50 p-4 dark:border-violet-900/60 dark:bg-violet-900/20">
            <div>
                <h4 class="font-black text-violet-950 dark:text-violet-100">School's out / Vacation</h4>
                <p class="mt-1 text-sm text-violet-800 dark:text-violet-200">Set one date or an inclusive break range. Student attendance and scanning are disabled for every saved date.</p>
            </div>
            <button type="button" id="toggle-school-break" aria-controls="school-break-form" aria-expanded="false" class="school-break-trigger inline-flex min-h-11 items-center justify-center rounded-xl border border-violet-500 bg-violet-700 px-5 py-3 text-sm font-black text-white shadow-lg shadow-violet-950/20 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-violet-300">+ Configure school break</button>
        </div>

        <form id="school-break-form" action="school-calendar-save.php" method="post" class="mt-4 hidden rounded-xl border border-violet-200 bg-white p-4 dark:border-violet-900/60 dark:bg-slate-900">
            <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="action" value="save_break">
            <div class="grid gap-3 md:grid-cols-4 md:items-end">
                <label class="text-sm font-bold text-slate-700 dark:text-slate-200">Starts
                    <input type="date" name="start_date" value="<?= $escape($calendarToday) ?>" required class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-4 py-3 dark:border-slate-700 dark:bg-slate-900">
                </label>
                <label class="text-sm font-bold text-slate-700 dark:text-slate-200">Ends
                    <input type="date" name="end_date" value="<?= $escape($calendarToday) ?>" required class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-4 py-3 dark:border-slate-700 dark:bg-slate-900">
                </label>
                <label class="text-sm font-bold text-slate-700 dark:text-slate-200">Label (optional)
                    <input type="text" name="label" maxlength="120" placeholder="e.g. Christmas break" class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-4 py-3 dark:border-slate-700 dark:bg-slate-900">
                </label>
                <button class="btn bg-violet-700 text-white hover:bg-violet-800">Save school break</button>
            </div>
            <p class="mt-3 text-xs text-slate-500">For one school-out date, use the same start and end date.</p>
        </form>

        <div class="mt-5 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4 dark:border-amber-900/60 dark:bg-amber-900/20">
            <div>
                <h4 class="font-black text-amber-950 dark:text-amber-100">Saturday / Remedial Class</h4>
                <p class="mt-1 text-sm text-amber-800 dark:text-amber-200">Enable attendance for selected grade levels on one approved Saturday. All other grades remain unavailable and are not auto-marked absent.</p>
            </div>
            <button type="button" id="toggle-grade-schedule" aria-controls="grade-schedule-form" aria-expanded="false" class="inline-flex min-h-11 items-center justify-center rounded-xl border border-amber-500 bg-amber-600 px-5 py-3 text-sm font-black text-white shadow-lg shadow-amber-950/20 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-amber-300">+ Schedule Saturday class</button>
        </div>

        <form id="grade-schedule-form" action="school-calendar-save.php" method="post" class="mt-4 hidden rounded-xl border border-amber-200 bg-white p-4 dark:border-amber-900/60 dark:bg-slate-900">
            <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="action" value="save_grade_schedule">
            <div class="grid gap-4 lg:grid-cols-3 lg:items-end">
                <label class="text-sm font-bold text-slate-700 dark:text-slate-200">Saturday date
                    <input type="date" id="grade-schedule-date" name="calendar_date" value="<?= $escape($calendarSaturday) ?>" required class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-4 py-3 dark:border-slate-700 dark:bg-slate-900">
                </label>
                <label class="text-sm font-bold text-slate-700 dark:text-slate-200">Class type
                    <select id="grade-schedule-type" name="class_type" class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-4 py-3 dark:border-slate-700 dark:bg-slate-900">
                        <option value="remedial">Remedial class</option>
                        <option value="saturday_class">Saturday class</option>
                    </select>
                </label>
                <label class="text-sm font-bold text-slate-700 dark:text-slate-200">Label / reason
                    <input type="text" name="label" maxlength="120" placeholder="e.g. Grade 8 math remediation" class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-4 py-3 dark:border-slate-700 dark:bg-slate-900">
                </label>
            </div>
            <fieldset class="mt-4">
                <legend class="text-sm font-black text-slate-800 dark:text-white">Eligible grade levels <span class="text-rose-600">(required)</span></legend>
                <div class="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-6">
                    <?php foreach (SCHOOL_CALENDAR_GRADES as $calendarGrade): ?>
                    <label class="flex min-h-11 cursor-pointer items-center gap-2 rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-sm font-bold text-slate-700 transition hover:border-amber-400 hover:bg-amber-50 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100">
                        <input type="checkbox" name="grades[]" value="<?= (int) $calendarGrade ?>" class="h-4 w-4 rounded border-slate-300 text-amber-600 focus:ring-amber-500">
                        Grade <?= (int) $calendarGrade ?>
                    </label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
            <p id="grade-schedule-error" class="mt-3 hidden rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm font-bold text-rose-700 dark:border-rose-900/60 dark:bg-rose-900/30 dark:text-rose-200" role="alert"></p>
            <div class="sticky bottom-0 z-10 -mx-4 mt-4 flex flex-wrap items-center gap-3 border-t border-amber-200 bg-white/95 px-4 pt-4 pb-1 shadow-[0_-8px_18px_-16px_rgba(120,53,15,.65)] backdrop-blur dark:border-amber-900/60 dark:bg-slate-900/95">
                <button type="submit" id="grade-schedule-submit" class="btn grade-schedule-save min-h-12">Save remedial class</button>
                <p class="text-xs text-slate-500">Only the selected grades can scan. Standard Grade 7–10 and Grade 11–12 cutoff rules still apply.</p>
            </div>
        </form>

        <form action="school-calendar-save.php" method="post" class="mt-5 flex flex-wrap items-end gap-3">
            <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="action" value="save">
            <label class="table-filter-control flex-1 text-sm font-bold text-slate-700 dark:text-slate-200">Date
                <input type="date" name="calendar_date" value="<?= $escape($calendarToday) ?>" required class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-4 py-3 dark:border-slate-700 dark:bg-slate-900">
            </label>
            <label class="table-filter-control flex-1 text-sm font-bold text-slate-700 dark:text-slate-200">Day type
                <select name="day_type" class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-4 py-3 dark:border-slate-700 dark:bg-slate-900">
                    <?php foreach (SCHOOL_CALENDAR_TYPES as $calendarType): ?>
                    <option value="<?= $escape($calendarType) ?>"><?= $escape(schoolCalendarTypeLabel($calendarType)) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="table-filter-control flex-[2] text-sm font-bold text-slate-700 dark:text-slate-200">Label (optional)
                <input type="text" name="label" maxlength="120" placeholder="e.g. Araw ng Kagitingan, typhoon signal #2" class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-4 py-3 dark:border-slate-700 dark:bg-slate-900">
            </label>
            <button class="btn btn-primary">Save date</button>
        </form>

        <div class="mt-6 w-full overflow-x-auto rounded-xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900">
            <table class="w-full min-w-[880px] text-left text-sm">
                <thead class="border-b border-slate-200 text-xs uppercase tracking-wider text-slate-500 dark:border-slate-800">
                    <tr>
                        <th class="px-4 py-3">Date</th>
                        <th class="px-4 py-3">Day</th>
                        <th class="px-4 py-3">Type</th>
                        <th class="px-4 py-3">Label</th>
                        <th class="px-4 py-3">Eligible grades</th>
                        <th class="px-4 py-3"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                    <?php if (!$calendarEntries): ?>
                    <tr>
                        <td colspan="6" class="px-4 py-12 text-center">
                            <p class="text-base font-black text-slate-800 dark:text-white">No calendar exceptions recorded.</p>
                            <p class="mt-1 text-sm text-slate-500">Every Monday–Friday is treated as a school day until you add a holiday, suspension, or special schedule.</p>
                        </td>
                    </tr>
                    <?php else: ?>
                    <?php foreach ($calendarEntries as $calendarEntry):
                        $calendarType = (string) $calendarEntry['DAY_TYPE'];
                        $calendarChip = match ($calendarType) {
                            'school', 'special' => 'bg-emerald-50 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300',
                            'holiday' => 'bg-rose-50 text-rose-700 dark:bg-rose-900/30 dark:text-rose-300',
                            'suspension', 'vacation' => 'bg-violet-50 text-violet-700 dark:bg-violet-900/30 dark:text-violet-300',
                            default => 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300',
                        };
                    ?>
                    <tr>
                        <td class="px-4 py-3 font-bold text-slate-900 dark:text-white"><?= $escape($calendarEntry['CALENDAR_DATE']) ?></td>
                        <td class="px-4 py-3 text-slate-600 dark:text-slate-300"><?= $escape(date('l', strtotime($calendarEntry['CALENDAR_DATE']))) ?></td>
                        <td class="px-4 py-3"><span class="rounded-full px-3 py-1 text-xs font-bold <?= $calendarChip ?>"><?= $escape(schoolCalendarTypeLabel($calendarType)) ?></span></td>
                        <td class="px-4 py-3 text-slate-600 dark:text-slate-300"><?= $escape($calendarEntry['LABEL'] ?: '—') ?></td>
                        <td class="px-4 py-3 text-slate-600 dark:text-slate-300"><?= $escape(schoolCalendarGradeScopeLabel($calendarEntry)) ?></td>
                        <td class="px-4 py-3">
                            <form action="school-calendar-save.php" method="post" onsubmit="return confirm('Remove this calendar entry?')">
                                <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['csrf_token']) ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="calendar_date" value="<?= $escape($calendarEntry['CALENDAR_DATE']) ?>">
                                <button class="btn btn-secondary btn-sm">Remove</button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
    <div id="rollover-workflow" <?= $scheduleOpen ? 'hidden' : '' ?>>
    <?php if ($error): ?><p class="mt-4 rounded-xl bg-rose-50 p-4 font-bold text-rose-700" role="alert"><?= $escape($error) ?></p><?php endif; ?>

    <?php if ($plan): ?>
    <!-- --------------------------------------------------------------------- -->
    <!-- Stepper                                                               -->
    <!-- --------------------------------------------------------------------- -->
    <div id="sticky-sentinel" class="h-px" aria-hidden="true"></div>
    <div id="sticky-step-nav" class="sticky top-16 z-10 -mx-4 border-b border-slate-200 bg-white/95 px-4 py-3 shadow-sm backdrop-blur-md transition-shadow duration-200 dark:border-slate-800 dark:bg-slate-900/95 sm:-mx-6 sm:px-6 lg:-mx-8 lg:px-8">
    <nav aria-label="Rollover steps">
        <div class="no-scrollbar flex w-full max-w-full items-center justify-between gap-2 overflow-x-auto sm:gap-4">
            <button type="button" class="step-nav-btn min-w-[10rem] flex-1 text-left sm:min-w-0 sm:text-center" data-target="#step-2"
                aria-current="step">
                <span class="step-nav-label font-bold text-slate-900">Step 1</span>
                <span class="step-nav-description ml-1.5 text-xs text-slate-500">Promotion &amp; strands</span>
            </button>
            <button type="button" class="step-nav-btn min-w-[10rem] flex-1 text-left sm:min-w-0 sm:text-center" data-target="#step-4"
                aria-current="false">
                <span class="step-nav-label font-bold text-slate-900">Step 2</span>
                <span class="step-nav-description ml-1.5 text-xs text-slate-500">Confirm next school year</span>
            </button>
        </div>
    </nav>
    </div>

    <!-- --------------------------------------------------------------------- -->
    <!-- Step 1 — Advisory-class roster                                        -->
    <!-- --------------------------------------------------------------------- -->
    <div id="step-1" hidden class="step-section scroll-mt-24 mt-10 mb-6 rounded-r-2xl border border-l-4 border-l-blue-600 border-slate-200 bg-blue-50/50 p-5 dark:border-slate-800 dark:bg-blue-900/20">
        <h2 class="text-2xl font-black text-blue-900 dark:text-blue-100">Step 1 · Advisory classes</h2>
        <p class="text-sm text-slate-500 mb-3">Review every enrolled student by Grade and advisory section. Final grades
            are summarized only as an overall GWA; a student without grades is promoted administratively.</p>

        <?php foreach ($advisoryGroups as $grade => $gradeSections): ?>
        <?php
            $sectionCount = count($gradeSections);
            $totalGradeStudents = array_sum(array_map(
                static fn(array $students): int => count($students),
                $gradeSections,
            ));
            // Include the strand in senior-high grade headers so "Grade 11
            // Academic" is distinguishable from a mixed Academic/Techpro group.
            $gradeStrands = [];
            foreach ($gradeSections as $students) {
                foreach ($students as $entry) {
                    $strand = trim((string) ($entry['student']['STRAND'] ?? ''));
                    if ($strand !== '') $gradeStrands[$strand] = true;
                }
            }
            $gradeName = 'Grade ' . (int) $grade;
            if ($gradeStrands) {
                $strandNames = array_keys($gradeStrands);
                sort($strandNames, SORT_NATURAL | SORT_FLAG_CASE);
                $gradeName .= ' ' . implode(' / ', $strandNames);
            }
        ?>
        <details class="group mb-4 overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-900">
            <summary class="flex cursor-pointer list-none select-none flex-wrap items-center justify-between gap-3 px-6 py-4 transition-colors hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-blue-200 dark:hover:bg-slate-800/50 dark:focus-visible:ring-blue-900">
                <div class="flex items-center gap-3">
                    <svg class="h-6 w-6 text-slate-700 transition-transform group-open:rotate-90 dark:text-slate-200" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M9 5l7 7-7 7" />
                    </svg>
                    <h3 class="text-lg font-bold text-slate-900 dark:text-slate-100"><?= $escape($gradeName) ?></h3>
                </div>
                <div class="flex items-center gap-2">
                    <span class="px-3 py-1 rounded-full text-xs font-bold bg-blue-500/10 text-blue-600 dark:text-blue-400 border border-blue-500/20">
                        <?= $sectionCount ?> section<?= $sectionCount === 1 ? '' : 's' ?>
                    </span>
                    <span class="px-3 py-1 rounded-full text-xs font-bold bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300">
                        <?= $totalGradeStudents ?> student<?= $totalGradeStudents === 1 ? '' : 's' ?>
                    </span>
                </div>
            </summary>

            <div class="p-5 border-t border-slate-100 dark:border-slate-800 space-y-4">
            <?php $sectionIndex = 0; foreach ($gradeSections as $sectionName => $students): $sectionIndex++;
                $studentCount = count($students);
                $firstEntry = $students ? reset($students) : [];
                $sectionStudent = $firstEntry['student'] ?? [];
                $sectionStrand = (string) ($sectionStudent['STRAND'] ?? '');
                $sectionValue = (string) ($sectionStudent['SECTION'] ?? $sectionName);
                $adviserKey = (int) $grade . '|' . $sectionStrand . '|' . $sectionValue;
                $sectionAdviser = $sectionAdvisers[$adviserKey] ?? 'Unassigned';
                $panelId = 'academic-section-' . (int) $grade . '-' . $sectionIndex;
            ?>
            <div class="rounded-xl border border-slate-200 dark:border-slate-800 overflow-hidden">
                <button type="button"
                    class="section-accordion-trigger flex w-full cursor-pointer items-center justify-between rounded-xl bg-slate-50 px-6 py-4 text-left text-lg font-bold text-slate-900 transition-all hover:bg-slate-100 dark:bg-slate-800/60 dark:text-slate-100"
                    onclick="toggleSectionDropdown(this)" aria-expanded="false" aria-controls="<?= $escape($panelId) ?>">
                    <span class="flex min-w-0 items-center gap-3">
                        <span class="flex h-9 w-9 flex-none items-center justify-center rounded-lg bg-blue-500/10 text-blue-700 dark:text-blue-300">
                            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8ZM22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                            </svg>
                        </span>
                        <span class="min-w-0">
                            <span class="block truncate text-lg"><?= $escape($sectionName) ?></span>
                            <?php if ($sectionStrand !== ''): ?>
                            <span class="mt-0.5 block text-xs font-semibold text-slate-500 dark:text-slate-400"><?= $escape($sectionStrand) ?></span>
                            <?php endif; ?>
                            <span class="mt-0.5 block text-xs font-semibold text-slate-500 dark:text-slate-400">Section adviser: <?= $escape($sectionAdviser) ?></span>
                        </span>
                    </span>
                    <span class="flex flex-none items-center gap-3">
                        <span class="inline-flex items-center rounded-full border border-slate-200 bg-white px-3 py-1 text-xs font-bold text-slate-600 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-300">
                            <?= number_format($studentCount) ?> student<?= $studentCount !== 1 ? 's' : '' ?>
                        </span>
                        <svg class="section-chevron h-6 w-6 flex-none text-slate-700 transition-transform duration-300 dark:text-slate-200" viewBox="0 0 20 20" fill="none" aria-hidden="true">
                            <path d="M5 7.5 10 12.5 15 7.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </span>
                </button>
                <div id="<?= $escape($panelId) ?>" class="section-accordion-panel hidden p-4 bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 mt-2 overflow-x-auto">
                    <table class="w-full min-w-[900px] text-left text-sm border-collapse">
                        <thead>
                            <tr class="border-b border-slate-200 text-xs uppercase tracking-wider text-slate-500 dark:border-slate-800 dark:text-slate-400">
                                <th scope="col" class="px-3 py-3 font-black">Student</th>
                                <th scope="col" class="px-3 py-3 font-black">LRN</th>
                                 <th scope="col" class="px-3 py-3 font-black">Section Adviser</th>
                                 <th scope="col" class="px-3 py-3 font-black">Overall GWA</th>
                                 <th scope="col" class="px-3 py-3 font-black">Promotion Eligibility</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <?php foreach ($students as $studentId => $entry):
                            $student = $entry['student'];
                            $standing = $entry['standing'];
                            $isGraduate = (int) $student['GRADE'] === 12 && $standing['decision'] !== 'Retained';
                            $isHonor = isset($manualHonorLookup[(string) $studentId]);
                            $eligibility = $isGraduate ? 'Graduate / Archive'
                                : ($standing['decision'] === 'Retained' ? 'Retained in current grade'
                                : ($isHonor ? 'Promoted · Honor Section 1' : 'Promoted · Regular Section'));
                            $displayName = trim(
                                ($student['LAST_NAME'] ?? '') . ', ' . ($student['FIRST_NAME'] ?? '') .
                                (!empty($student['MIDDLE_NAME']) ? ', ' . $student['MIDDLE_NAME'] : ''),
                                ', ',
                            ) ?: (string) ($student['STUDENT_NAME'] ?? '');
                        ?>
                        <tr class="align-top hover:bg-slate-50/80 dark:hover:bg-slate-800/40">
                            <td class="px-3 py-3">
                                <p class="font-bold text-slate-900 dark:text-white"><?= $escape($displayName) ?></p>
                                <p class="mt-0.5 text-xs text-slate-500">
                                    Grade <?= (int) ($student['GRADE'] ?? $grade) ?><?= ($student['STRAND'] ?? '') !== '' ? ' · ' . $escape($student['STRAND']) : '' ?>
                                </p>
                            </td>
                            <td class="px-3 py-3 font-mono text-xs font-semibold text-slate-600 dark:text-slate-300"><?= $escape($studentId) ?></td>
                            <td class="px-3 py-3 font-semibold text-slate-700 dark:text-slate-200"><?= $escape($sectionAdviser) ?></td>
                            <td class="px-3 py-3 font-semibold text-slate-900 dark:text-white">
                                <?= $standing['average'] === null ? 'Not recorded' : $escape(number_format((float) $standing['average'], 2)) ?>
                            </td>
                            <td class="px-3 py-3"><span class="inline-flex items-center rounded-full border border-emerald-500/20 bg-emerald-500/10 px-2.5 py-1 text-xs font-bold text-emerald-700 dark:text-emerald-300"><?= $escape($eligibility) ?></span></td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <?php endforeach; ?>
            </div>
        </details>
        <?php endforeach; ?>

    </div>

    <!-- --------------------------------------------------------------------- -->
    <!-- Step 2 — Student Promotion Review                                     -->
    <!-- --------------------------------------------------------------------- -->
    <div id="step-2" class="step-section scroll-mt-24 mt-12 mb-6 rounded-r-2xl border border-l-4 border-l-emerald-600 border-slate-200 bg-emerald-50/50 p-5 dark:border-slate-800 dark:bg-emerald-900/20">
        <h2 class="text-2xl font-black text-emerald-900 dark:text-emerald-100">Step 1 · Grade 10 promotion and strand review</h2>
        <p class="text-sm text-slate-500 mb-3">Review Grade 10 learners before rollover. Passing learners without a selected strand will become Grade 11, Pending, and Unassigned until an administrator records their Academic or Techpro strand and section.</p>

        <div class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
            <?php
            $step2Cards = [
                'grade10_ready' => ['Grade 10 ready', $grade10Ready],
                'pending_strand' => ['Pending strand', $grade10Pending],
                'retained' => ['Grade 10 retained', $grade10Retained],
            ];
            foreach ($step2Cards as $key => $card): ?>
            <div class="rounded-xl border border-slate-200 p-3 dark:border-slate-700">
                <p class="text-xs text-slate-500"><?= $escape($card[0]) ?></p>
                <p class="mt-1 text-xl font-black text-slate-900 dark:text-white" data-summary="<?= $escape($key) ?>"><?= (int)$card[1] ?></p>
            </div>
            <?php endforeach; ?>
        </div>

        <form id="rollover-choices-form" method="post" action="school-year-rollover.php" class="mt-4 rounded-xl border border-blue-200 bg-blue-50 p-4">
            <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['csrf_token']) ?>">
            <?php foreach ($controls as $index => $source): ?>
            <input type="hidden" name="plans[<?= $index ?>][from_grade]" value="<?= (int)$source['from_grade'] ?>">
            <input type="hidden" name="plans[<?= $index ?>][from_strand]" value="<?= $escape($source['from_strand']) ?>">
            <?php foreach ($source['targets'] as $targetIndex => $target): ?>
            <input type="hidden" name="plans[<?= $index ?>][targets][<?= $targetIndex ?>][strand]" value="<?= $escape($target['strand']) ?>">
            <?php endforeach; endforeach; ?>
            <input type="hidden" name="sectioning_seed" value="<?= (int) $sectioningSeed ?>">
            <p class="text-sm text-blue-900">Passing Grade 10 learners remain pending and unassigned until their chosen Academic or Techpro strand is recorded. Record Dropped, Transferred, or Expelled from the individual student record before rollover. Grade 12 graduation requires complete Grade 11 and Grade 12 records plus an authorized approval.</p>
            <?php foreach ($grade10StrandCandidates as $strandStudentId => $strandRecord): ?>
            <input type="hidden" data-strand-choice data-student-id="<?= $escape($strandStudentId) ?>" data-manual-honor="<?= isset($manualHonorLookup[(string) $strandStudentId]) ? 'true' : 'false' ?>" name="strand_choices[<?= $escape($strandStudentId) ?>]" value="<?= $escape((string) ($choices['strand_choices'][$strandStudentId] ?? '')) ?>">
            <?php endforeach; ?>
        </form>

        <?php if ($honorSectionReviews): ?>
        <section class="mt-5 rounded-xl border border-violet-200 bg-violet-50/70 p-4 dark:border-violet-900/60 dark:bg-violet-500/10" aria-labelledby="honor-section-review-title">
            <h3 id="honor-section-review-title" class="font-black text-violet-950 dark:text-violet-100">Honor students for next school year</h3>
            <p class="mt-1 text-sm text-violet-900 dark:text-violet-200">Choose the honor section for each next-year grade and strand. At rollover, only selected honor students go there; all remaining students are randomized and balanced across the other two sections.</p>
            <div class="mt-3 grid gap-3 sm:grid-cols-2">
                <?php foreach ($honorSectionReviews as $destinationKey => $review): ?>
                <label class="rounded-lg border border-violet-200 bg-white p-3 dark:border-violet-800 dark:bg-slate-900">
                    <span class="block font-bold text-slate-900 dark:text-white">Grade <?= (int) $review['grade'] ?><?= $review['strand'] !== '' ? ' · ' . $escape($review['strand']) : '' ?></span>
                    <span class="mt-0.5 block text-xs text-slate-500"><?= (int) $review['count'] ?> selected honor student<?= $review['count'] === 1 ? '' : 's' ?></span>
                    <?php if ($review['options']): ?>
                    <select form="rollover-choices-form" name="honor_sections[<?= $escape($destinationKey) ?>]" class="field mt-2 h-10 w-full">
                        <?php foreach ($review['options'] as $option): ?>
                        <option value="<?= (int) $option['SECTION_ID'] ?>" <?= $review['selected'] === (int) $option['SECTION_ID'] ? 'selected' : '' ?>><?= $escape($option['SECTION']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php else: ?>
                    <span class="mt-2 block text-sm font-semibold text-slate-700 dark:text-slate-200">A new honor section will be created automatically.</span>
                    <?php endif; ?>
                </label>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

        <?php
            $academicAssigned = count(array_filter($grade10StrandCandidates, static fn(array $record, string $studentId): bool => ($choices['strand_choices'][$studentId] ?? '') === 'Academic', ARRAY_FILTER_USE_BOTH));
            $techproAssigned = count(array_filter($grade10StrandCandidates, static fn(array $record, string $studentId): bool => ($choices['strand_choices'][$studentId] ?? '') === 'Techpro', ARRAY_FILTER_USE_BOTH));
        ?>
        <div class="hidden mt-4 grid gap-4 md:grid-cols-2">
            <button type="button" data-open-strand-modal="Academic" class="rounded-2xl border border-blue-200 bg-blue-50 p-5 text-left transition hover:border-blue-400 hover:bg-blue-100 focus:outline-none focus:ring-4 focus:ring-blue-200 dark:border-blue-900/60 dark:bg-blue-500/10 dark:hover:bg-blue-500/15">
                <span class="flex items-center justify-between gap-3"><span class="text-lg font-black text-blue-950 dark:text-blue-100">Academic</span><span data-strand-count="Academic" class="rounded-full bg-blue-600 px-2.5 py-1 text-xs font-black text-white"><?= $academicAssigned ?></span></span>
                <span class="mt-2 block text-sm text-blue-900 dark:text-blue-200">Select one or more Grade 10 learners for the Academic strand.</span>
            </button>
            <button type="button" data-open-strand-modal="Techpro" class="rounded-2xl border border-violet-200 bg-violet-50 p-5 text-left transition hover:border-violet-400 hover:bg-violet-100 focus:outline-none focus:ring-4 focus:ring-violet-200 dark:border-violet-900/60 dark:bg-violet-500/10 dark:hover:bg-violet-500/15">
                <span class="flex items-center justify-between gap-3"><span class="text-lg font-black text-violet-950 dark:text-violet-100">Techpro</span><span data-strand-count="Techpro" class="rounded-full bg-violet-600 px-2.5 py-1 text-xs font-black text-white"><?= $techproAssigned ?></span></span>
                <span class="mt-2 block text-sm text-violet-900 dark:text-violet-200">Select one or more Grade 10 learners for the Techpro strand.</span>
            </button>
        </div>

        <?php $step2Groups = [
            'grade10_review' => ['Grade 10 learners', 'Choose Academic or Techpro only after the learner has made a strand choice. Leaving it unassigned promotes the learner as Pending Grade 11 with no strand or section.', $grade10Review],
        ]; ?>
        <?php foreach ($step2Groups as $key => $grp): [$title, $blurb, $items] = $grp; ?>
        <div class="mt-4 rounded-xl border border-slate-200 dark:border-slate-700 overflow-hidden">
            <div class="bg-slate-50 px-4 py-2.5 dark:bg-slate-800/50 border-b border-slate-200 dark:border-slate-700/50 flex items-center justify-between">
                <div>
                    <span class="font-bold text-slate-900 dark:text-white"><?= $escape($title) ?></span>
                    <p class="text-xs text-slate-500 mt-0.5"><?= $escape($blurb) ?></p>
                </div>
                <span class="font-bold text-sm"><?= number_format(count($items)) ?></span>
            </div>
            <div class="p-3">
                <?php if (count($items) === 0): ?>
                <p class="text-sm text-slate-500">None.</p>
                <?php else: ?>
                <?php $studentsByGrade = []; foreach ($items as $sid => $record) {
                    $studentsByGrade[(int) $record['student']['GRADE']][$sid] = $record;
                } ksort($studentsByGrade, SORT_NUMERIC); ?>
                <div class="grid gap-4 md:grid-cols-2">
                    <button type="button" data-open-strand-modal="Academic" class="rounded-2xl border border-blue-200 bg-blue-50 p-5 text-left transition hover:border-blue-400 hover:bg-blue-100 focus:outline-none focus:ring-4 focus:ring-blue-200 dark:border-blue-900/60 dark:bg-blue-500/10 dark:hover:bg-blue-500/15">
                        <span class="flex items-center justify-between gap-3"><span class="text-lg font-black text-blue-950 dark:text-blue-100">Academic</span><span data-strand-count="Academic" class="rounded-full bg-blue-600 px-2.5 py-1 text-xs font-black text-white"><?= $academicAssigned ?></span></span>
                        <span class="mt-2 block text-sm text-blue-900 dark:text-blue-200">Choose multiple learners from the Grade 10 section-filtered list.</span>
                    </button>
                    <button type="button" data-open-strand-modal="Techpro" class="rounded-2xl border border-violet-200 bg-violet-50 p-5 text-left transition hover:border-violet-400 hover:bg-violet-100 focus:outline-none focus:ring-4 focus:ring-violet-200 dark:border-violet-900/60 dark:bg-violet-500/10 dark:hover:bg-violet-500/15">
                        <span class="flex items-center justify-between gap-3"><span class="text-lg font-black text-violet-950 dark:text-violet-100">Techpro</span><span data-strand-count="Techpro" class="rounded-full bg-violet-600 px-2.5 py-1 text-xs font-black text-white"><?= $techproAssigned ?></span></span>
                        <span class="mt-2 block text-sm text-violet-900 dark:text-violet-200">Choose multiple learners from the Grade 10 section-filtered list.</span>
                    </button>
                </div>
                <p class="mt-4 text-sm text-slate-500">Open a strand to choose pending Grade 11 learners. Use the section filter inside the modal, then refresh this review after assigning selections.</p>
                <div class="hidden space-y-3">
                <?php foreach ($studentsByGrade as $sourceGrade => $gradeStudents):
                    $gradePanelId = 'promotion-' . $key . '-grade-' . $sourceGrade;
                ?>
                <details class="group overflow-hidden rounded-xl border border-slate-200 bg-white dark:border-slate-700 dark:bg-slate-900">
                    <summary class="flex cursor-pointer list-none select-none items-center justify-between gap-3 px-6 py-4 transition-colors hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-blue-200 dark:hover:bg-slate-800/50 dark:focus-visible:ring-blue-900" aria-controls="<?= $escape($gradePanelId) ?>">
                        <span class="flex items-center gap-3 text-lg font-bold text-slate-900 dark:text-slate-100">
                            <svg class="h-6 w-6 flex-none text-slate-700 transition-transform group-open:rotate-90 dark:text-slate-200" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M9 5l7 7-7 7" />
                            </svg>
                            Grade <?= (int) $sourceGrade ?>
                        </span>
                        <span class="rounded-full bg-slate-100 px-3 py-1 text-sm font-bold text-slate-700 dark:bg-slate-800 dark:text-slate-200">
                            <?= number_format(count($gradeStudents)) ?> student<?= count($gradeStudents) === 1 ? '' : 's' ?>
                        </span>
                    </summary>
                    <div id="<?= $escape($gradePanelId) ?>" class="border-t border-slate-200 p-1 dark:border-slate-700">
                <div class="overflow-x-auto rounded-xl border border-slate-100 dark:border-slate-700">
                    <table class="w-full text-left text-sm">
                        <thead><tr class="border-b border-slate-100 text-slate-500 dark:border-slate-800">
                            <th class="px-3 py-3">Student / LRN</th>
                            <th class="px-3 py-3">Grade / section</th>
                            <th class="px-3 py-3">Overall GWA</th>
                            <th class="px-3 py-3">Academic record</th>
                            <th class="px-3 py-3">Outcome</th>
                            <th class="hidden">Grade 11 strand</th>
                            <th class="px-3 py-3">Placement next year</th>
                        </tr></thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <?php foreach ($gradeStudents as $sid => $record): $s = $record['student']; $st = $record['standing']; ?>
                        <tr class="align-top hover:bg-slate-50/80 dark:hover:bg-slate-800/40">
                            <td class="px-3 py-3"><strong><?= htmlspecialchars($s['STUDENT_NAME']) ?></strong>
                                <div class="text-xs text-slate-500"><?= htmlspecialchars($sid) ?></div></td>
                            <td class="px-3 py-3">Grade <?= (int)$s['GRADE'] ?>
                                <div class="text-xs text-slate-500"><?= htmlspecialchars(trim($s['STRAND'].' '.$s['SECTION'])) ?></div></td>
                            <td class="px-3 py-3">
                                <?= $st['average'] === null
                                    ? '<span class="text-slate-500">Not recorded</span>'
                                    : htmlspecialchars(number_format((float) $st['average'], 2, '.', '')) ?>
                            </td>
                            <td class="px-3 py-3">
                                <?php if ((int) $s['GRADE'] === 12): ?>
                                <p class="text-xs font-bold <?= (int) $st['failed'] === 0 ? 'text-emerald-700' : 'text-rose-700' ?>">
                                    <?= (int) $st['failed'] === 0 ? 'Eligible to graduate' : (int) $st['failed'] . ' failed subject' . ((int) $st['failed'] === 1 ? '' : 's') ?>
                                </p>
                                <p class="mt-1 text-xs text-slate-500">Graduation requires passing every recorded subject.</p>
                                <?php else: ?>
                                <p class="text-xs text-slate-500"><?= (int) $st['failed'] ?> failed subject<?= (int) $st['failed'] === 1 ? '' : 's' ?></p>
                                <?php endif; ?>
                                <a class="mt-1 inline-flex text-xs font-bold text-blue-700 hover:text-blue-900" href="edit-student.php?id=<?= (int) $s['ID'] ?>&tab=academic">Review grades</a>
                            </td>
                            <td class="px-3 py-3">
                                <?php if (!empty($st['teacher_retained'])): ?>
                                <span class="rounded-full bg-rose-500/10 px-2 py-1 text-xs font-bold text-rose-700">Teacher flagged Retained</span>
                                <?php elseif (($s['ENROLLMENT_STATUS'] ?? '') === 'Enrolled'): ?>
                                <select form="rollover-choices-form" name="outcomes[<?= $escape($sid) ?>]" class="rounded border border-slate-300 bg-white px-2 py-1 text-xs">
                                    <option value="" <?= empty($choices['outcomes'][$sid]) ? 'selected' : '' ?>>Automatic outcome</option>
                                    <?php if ((int) $s['GRADE'] < 12): ?>
                                    <option value="Retained" <?= ($choices['outcomes'][$sid] ?? '') === 'Retained' ? 'selected' : '' ?>>Retained</option>
                                    <?php endif; ?>
                                </select>
                                <?php else: ?><span class="text-slate-500"><?= $escape($st['decision']) ?></span><?php endif; ?>
                            </td>
                            <td class="hidden">
                                <?php if ($key === 'grade10_review' && (int) $s['GRADE'] === 10 && $st['decision'] !== 'Retained'): ?>
                                <?php $selectedStrand = (string) ($choices['strand_choices'][$sid] ?? ''); ?>
                                <fieldset class="flex min-w-[210px] flex-wrap gap-1.5" aria-label="Grade 11 strand for <?= $escape($s['STUDENT_NAME']) ?>">
                                    <?php foreach (['' => 'Pending', 'Academic' => 'Academic', 'Techpro' => 'Techpro'] as $strandValue => $strandLabel): ?>
                                    <label class="inline-flex cursor-pointer items-center gap-1 rounded-full border border-slate-300 bg-white px-2 py-1 text-xs font-semibold text-slate-700 transition hover:border-blue-400 hover:bg-blue-50 dark:border-slate-600 dark:bg-slate-800 dark:text-slate-200 dark:hover:border-blue-400 dark:hover:bg-blue-500/10">
                                        <input form="rollover-choices-form" type="radio" name="strand_choices[<?= $escape($sid) ?>]" value="<?= $escape($strandValue) ?>" class="h-3.5 w-3.5 accent-blue-600" disabled <?= $selectedStrand === $strandValue ? 'checked' : '' ?>>
                                        <?= $escape($strandLabel) ?>
                                    </label>
                                    <?php endforeach; ?>
                                </fieldset>
                                <?php else: ?><span class="text-slate-500">—</span><?php endif; ?>
                            </td>
                            <td class="px-3 py-3">
                                <?php if ($st['decision'] === 'Pending strand selection'): ?>
                                <span class="font-bold text-amber-700">Pending learner strand selection</span>
                                <?php elseif ((int) $s['GRADE'] === 12 && $st['decision'] !== 'Retained'): ?>
                                <span class="font-bold text-violet-700">Graduated / Archived</span>
                                <?php elseif ((int) $s['GRADE'] === 12): ?>
                                <span class="font-bold text-rose-700">Retained in Grade 12</span>
                                <?php else: ?>
                                <?= $record['placement'] ? htmlspecialchars($record['placement']['SECTION'].' '.$record['placement']['STRAND']) : '<span class="text-slate-500">No section change</span>' ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                    </div>
                </details>
                <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>

        <p class="mt-4 text-right text-xs font-semibold text-slate-500" aria-live="polite">Grade 10 strand choices and outcomes update this review automatically.</p>

    </div>

    <div id="strand-assignment-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-950/60 p-4" role="dialog" aria-modal="true" aria-labelledby="strand-assignment-title" aria-describedby="strand-assignment-copy">
        <div class="flex max-h-[90vh] w-full max-w-3xl flex-col rounded-2xl bg-white shadow-2xl dark:bg-slate-900">
            <div class="flex items-start justify-between gap-4 border-b border-slate-200 p-5 dark:border-slate-800">
                <div>
                    <h2 id="strand-assignment-title" class="text-xl font-black text-slate-900 dark:text-white">Assign Grade 11 strand</h2>
                    <p id="strand-assignment-copy" class="mt-1 text-sm text-slate-500 dark:text-slate-400">Select Grade 10 learners to assign in bulk.</p>
                </div>
                <button type="button" data-close-strand-modal class="rounded-lg p-2 text-slate-400 transition hover:bg-slate-100 hover:text-slate-800 dark:hover:bg-slate-800" aria-label="Close">×</button>
            </div>
            <div class="flex flex-wrap items-end justify-between gap-3 border-b border-slate-200 p-5 dark:border-slate-800">
                <label for="strand-student-search" class="block min-w-56 flex-1 text-sm font-bold text-slate-700 dark:text-slate-200">Search students
                    <input id="strand-student-search" type="search" autocomplete="off" placeholder="Name or LRN"
                        class="mt-2 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2 font-normal dark:border-slate-700 dark:bg-slate-950 dark:text-white">
                </label>
                <label class="block min-w-52 text-sm font-bold text-slate-700 dark:text-slate-200">Grade 10 section
                    <select id="strand-section-filter" class="mt-2 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950">
                        <option value="">All Grade 10 sections</option>
                        <?php foreach ($grade10SectionNames as $grade10SectionName): ?>
                        <option value="<?= $escape($grade10SectionName) ?>"><?= $escape($grade10SectionName) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button type="button" id="select-visible-strand-students" class="btn btn-secondary">Select visible</button>
            </div>
            <div id="strand-student-list" class="min-h-0 flex-1 space-y-2 overflow-y-auto p-5">
                <?php foreach ($grade10StrandCandidates as $strandStudentId => $strandRecord):
                    $strandStudent = $strandRecord['student'];
                    $strandStudentSection = trim((string) ($strandStudent['SECTION'] ?? '')) ?: 'Unassigned section';
                    $strandStudentName = trim((string) ($strandStudent['STUDENT_NAME'] ?? ''));
                ?>
                <label data-strand-student-row data-section="<?= $escape($strandStudentSection) ?>" data-search="<?= $escape($strandStudentName . ' ' . $strandStudentId) ?>" class="flex cursor-pointer items-center gap-3 rounded-xl border border-slate-200 p-3 transition hover:border-blue-300 hover:bg-blue-50 dark:border-slate-700 dark:hover:border-blue-700 dark:hover:bg-blue-500/10">
                    <input type="checkbox" data-strand-student value="<?= $escape($strandStudentId) ?>" class="h-4 w-4 rounded border-slate-300 accent-blue-600">
                    <span class="min-w-0 flex-1"><span class="block truncate font-bold text-slate-900 dark:text-white"><?= $escape($strandStudentName) ?></span><span class="mt-0.5 block text-xs text-slate-500 dark:text-slate-400">LRN <?= $escape($strandStudentId) ?> · Grade 10 · <?= $escape($strandStudentSection) ?></span></span>
                    <span data-current-strand="<?= $escape($strandStudentId) ?>" class="shrink-0 rounded-full bg-slate-100 px-2 py-1 text-xs font-bold text-slate-600 dark:bg-slate-800 dark:text-slate-300">Pending</span>
                </label>
                <?php endforeach; ?>
                <p id="strand-student-empty" hidden class="rounded-xl border border-dashed border-slate-300 p-6 text-center text-sm text-slate-500 dark:border-slate-700 dark:text-slate-400">No learners match this search and section.</p>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 p-5 dark:border-slate-800">
                <p id="strand-selection-count" class="text-sm font-semibold text-slate-500">0 selected</p>
                <div class="flex gap-2"><button type="button" data-close-strand-modal class="btn btn-secondary">Cancel</button><button type="button" id="apply-strand-selection" class="btn btn-primary">Assign selected learners</button></div>
            </div>
        </div>
    </div>

    <!-- --------------------------------------------------------------------- -->
    <!-- Step 3 — Section Assignment Preview                                   -->
    <!-- --------------------------------------------------------------------- -->
    <div id="step-3" hidden class="step-section scroll-mt-24 mt-12 mb-6 rounded-r-2xl border border-l-4 border-l-purple-600 border-slate-200 bg-purple-50/50 p-5 dark:border-slate-800 dark:bg-purple-900/20">
        <h2 class="text-2xl font-black text-purple-900 dark:text-purple-100">Step 3 · Section assignment preview</h2>
        <p class="text-sm text-slate-500 mb-3">Destination grades, sections, capacities and adviser assignments.
            Manually selected honor students are placed in the section chosen by the administrator. All remaining
            students are randomized and split <strong>evenly across the other two sections</strong>. Academic and
            Techpro strands remain separate.</p>

        <?php
        $destinationGroups = [];
        foreach ($plan['destinations'] as $destination) {
            $destinationKey = (int) $destination['grade'] . '|' . (string) $destination['strand'];
            if (!isset($destinationGroups[$destinationKey])) {
                $destinationGroups[$destinationKey] = [
                    'grade' => (int) $destination['grade'],
                    'strand' => (string) $destination['strand'],
                    'assignments' => [],
                ];
            }
            foreach ($destination['groups'] as $group) {
                $destinationGroups[$destinationKey]['assignments'][] = $group;
            }
        }
        $destinationGroups = array_filter(
            $destinationGroups,
            static fn(array $destinationGroup): bool => count($destinationGroup['assignments']) > 0,
        );
        uasort($destinationGroups, static function (array $left, array $right): int {
            return $left['grade'] <=> $right['grade'] ?: strnatcasecmp($left['strand'], $right['strand']);
        });
        ?>
        <?php if (!$destinationGroups): ?>
        <p class="mt-4 rounded-xl border border-slate-200 px-4 py-3 text-center text-slate-500 dark:border-slate-700">No section assignments in this preview.</p>
        <?php else: ?>
        <div class="mt-4 space-y-4">
        <?php $destinationIndex = 0; foreach ($destinationGroups as $destinationGroup): $destinationIndex++;
            $destinationPanelId = 'destination-grade-' . $destinationIndex;
            $sectionCount = count($destinationGroup['assignments']);
        ?>
        <details class="group overflow-hidden rounded-xl border border-slate-200 bg-white dark:border-slate-700 dark:bg-slate-900">
            <summary class="flex cursor-pointer list-none select-none items-center justify-between gap-3 px-6 py-4 transition-colors hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-blue-200 dark:hover:bg-slate-800/50 dark:focus-visible:ring-blue-900">
                <span class="flex items-center gap-3 text-lg font-bold text-slate-900 dark:text-slate-100">
                    <svg class="h-6 w-6 flex-none text-slate-700 transition-transform group-open:rotate-90 dark:text-slate-200" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M9 5l7 7-7 7" />
                    </svg>
                    Target: Grade <?= (int) $destinationGroup['grade'] ?><?= $destinationGroup['strand'] !== '' ? ' ' . $escape($destinationGroup['strand']) : '' ?>
                </span>
                <span class="rounded-full bg-slate-100 px-3 py-1 text-sm font-bold text-slate-700 dark:bg-slate-800 dark:text-slate-200">
                    <?= number_format($sectionCount) ?> Section<?= $sectionCount === 1 ? '' : 's' ?> Assigned
                </span>
            </summary>
            <div id="<?= $escape($destinationPanelId) ?>" class="overflow-x-auto border-t border-slate-200 dark:border-slate-700">
                <table class="w-full min-w-[820px] text-left text-sm">
                    <thead>
                    <tr class="border-b border-slate-200 text-slate-500 dark:border-slate-800">
                        <th class="px-4 py-3">Section</th>
                        <th class="px-4 py-3">Type</th>
                        <th class="px-4 py-3">Capacity</th>
                        <th class="px-4 py-3">Staying</th>
                        <th class="px-4 py-3">Incoming</th>
                        <th class="px-4 py-3">Total / capacity</th>
                        <th class="px-4 py-3">Active teacher / adviser</th>
                    </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                    <?php foreach ($destinationGroup['assignments'] as $group):
                        $section = $group['section'];
                        $incoming = count($group['students']);
                        $staying = (int) ($section['EXISTING_COUNT'] ?? 0);
                        $teacherKey = (int) $destinationGroup['grade'] . '|' . $destinationGroup['strand'] . '|' . $section['SECTION'];
                        $teacherLabel = $sectionAdvisers[$teacherKey] ?? '';
                    ?>
                    <tr class="align-top hover:bg-slate-50/80 dark:hover:bg-slate-800/40">
                        <td class="px-4 py-3 font-bold">
                            <?= htmlspecialchars($section['SECTION']) ?>
                            <?php if (!empty($section['VIRTUAL'])): ?><span class="ml-1 text-xs font-bold text-amber-700">New regular overflow</span><?php endif; ?>
                        </td>
                        <td class="px-4 py-3"><?= !empty($section['IS_HONOR']) ? '<span class="font-bold text-violet-700">Honor</span>' : '<span class="text-slate-600 dark:text-slate-300">Regular</span>' ?></td>
                        <td class="px-4 py-3"><?= sectionCapacity($section, $context['default'] ?? 40) ?></td>
                        <td class="px-4 py-3"><?= $staying ?></td>
                        <td class="px-4 py-3"><?= $incoming ?></td>
                        <td class="px-4 py-3 font-bold"><?= $incoming + $staying ?> / <?= sectionCapacity($section, $context['default'] ?? 40) ?></td>
                        <td class="px-4 py-3 text-slate-600 dark:text-slate-300"><?= $teacherLabel !== '' ? $escape($teacherLabel) : '<span class="text-slate-500">No section adviser assigned</span>' ?></td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>
        <?php endforeach; ?>
        </div>
        <?php endif; ?>

    </div>

    <!-- --------------------------------------------------------------------- -->
    <!-- Step 4 — Final Rollover Confirmation                                  -->
    <!-- --------------------------------------------------------------------- -->
    <div id="step-4" class="step-section scroll-mt-24 mt-12 mb-6 rounded-r-2xl border border-l-4 border-l-rose-600 border-slate-200 bg-rose-50/50 p-5 dark:border-slate-800 dark:bg-rose-900/20">
        <h2 class="text-2xl font-black text-rose-900 dark:text-rose-100">Step 2 · Confirm next school year</h2>
        <p class="text-sm text-slate-500 mb-3">Review the summary below. Confirming promotes students, creates new
            sections, archives eligible Grade 12 graduates and advances to the next school year. You can undo this from the school year page.</p>

        <div class="mt-4 rounded-xl border border-slate-200 p-4 dark:border-slate-700">
            <h4 class="font-bold text-slate-900 dark:text-white mb-2">Summary of changes</h4>
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                <?php
                $step4Cards = [
                    'pending_strand' => ['Pending Grade 11 strand', count($pendingStrand)],
                    'promoted' => ['Promoted (Grades 7–11)', count($promoted)],
                    'honor' => ['Selected honors (chosen section)', count($honor)],
                    'regular' => ['Regular students (Sections 2 and 3)', count($regular)],
                    'graduated' => ['Graduated (Grade 12)', count($graduated)],
                    'transferred' => ['Transferred / Archived', count($transferred)],
                    'dropped' => ['Dropped / Archived', count($dropped)],
                    'expelled' => ['Expelled / Archived', count($expelled)],
                ];
                foreach ($step4Cards as $key => $card): ?>
                <div class="rounded-xl border border-slate-200 p-3 dark:border-slate-700">
                    <p class="text-xs text-slate-500"><?= $escape($card[0]) ?></p>
                    <p class="mt-1 text-xl font-black text-slate-900 dark:text-white" data-summary="<?= $escape($key) ?>"><?= (int)$card[1] ?></p>
                </div>
                <?php endforeach; ?>
            </div>
            <p class="mt-3 text-xs text-slate-500">All promotions, honor/regular sectioning, Grade 12 archiving and the
                school-year advance are executed atomically in one SQL transaction. Historical grade, strand and
                section snapshots remain in <code>student_school_history</code> and the run audit tables for undo.</p>
        </div>

        <form id="rollover-form" action="run-school-year-rollover.php" method="post" class="mt-6 space-y-4">
            <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="expected_school_year" value="<?= $escape($activeSchoolYear) ?>">
            <input type="hidden" name="preview_fingerprint" value="<?= $escape($plan['fingerprint'] ?? '') ?>">
            <input type="hidden" name="sectioning_seed" value="<?= (int) $sectioningSeed ?>">
            <?php foreach ($controls as $index => $source): ?>
            <input type="hidden" name="plans[<?= $index ?>][from_grade]" value="<?= (int)$source['from_grade'] ?>">
            <input type="hidden" name="plans[<?= $index ?>][from_strand]" value="<?= $escape($source['from_strand']) ?>">
            <?php foreach ($source['targets'] as $targetIndex => $target): ?>
            <input type="hidden" name="plans[<?= $index ?>][targets][<?= $targetIndex ?>][strand]" value="<?= $escape($target['strand']) ?>">
            <?php endforeach; endforeach; ?>
            <?php foreach ($choices['outcomes'] as $studentId => $selectedOutcome): ?>
            <?php if (is_string($studentId) && is_string($selectedOutcome) && $selectedOutcome === 'Retained'): ?>
            <input type="hidden" name="outcomes[<?= $escape($studentId) ?>]" value="<?= $escape($selectedOutcome) ?>">
            <?php endif; endforeach; ?>
            <?php foreach ($plan['students'] as $studentId => $record): ?>
            <?php if ((int)$record['student']['GRADE'] === 10): ?>
                <input type="hidden" name="strand_choices[<?= $escape($studentId) ?>]" value="<?= $escape($choices['strand_choices'][$studentId] ?? '') ?>">
            <?php endif; ?>
            <?php endforeach; ?>
            <?php foreach ($choices['honor_sections'] as $destinationKey => $sectionId): ?>
            <?php if (is_string($destinationKey) && ctype_digit((string) $sectionId)): ?>
            <input type="hidden" name="honor_sections[<?= $escape($destinationKey) ?>]" value="<?= (int) $sectionId ?>">
            <?php endif; endforeach; ?>

            <div class="rounded-xl border border-rose-200 bg-rose-50 p-4">
                <p class="font-bold text-rose-800">Confirmation safeguards</p>
                <?php if (!empty($plan['academic_incomplete'])): ?>
                <p id="rollover-academic-blocker" class="mt-2 text-sm font-semibold text-rose-700">
                    <?= (int)($plan['summary']['incomplete'] ?? 0) ?> learner<?= (int)($plan['summary']['incomplete'] ?? 0) === 1 ? '' : 's' ?> need<?= (int)($plan['summary']['incomplete'] ?? 0) === 1 ? 's' : '' ?> complete grades before promotion.
                </p>
                <?php endif; ?>
                <label class="mt-3 flex items-center gap-2 text-sm font-bold">
                    <input type="checkbox" name="end_school_year_confirmation" value="1" required>
                    The school year has ended and I have reviewed both steps.
                </label>
                <label class="mt-4 block text-sm font-bold">Administrator password to promote students
                    <input type="password" name="current_password" autocomplete="current-password" required class="mt-2 block w-full max-w-sm rounded-xl border border-slate-300 bg-white px-4 py-3 dark:border-slate-700 dark:bg-slate-900">
                </label>
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <a href="school-year-rollover.php" class="btn btn-secondary">Back to preview</a>
                <button type="submit" data-run-rollover
                    <?= !$plan || !empty($plan['blocked']) ? 'disabled' : '' ?>
                    <?= !empty($plan['academic_incomplete']) ? 'aria-describedby="rollover-academic-blocker"' : '' ?>
                    class="btn btn-danger mt-0 disabled:cursor-not-allowed disabled:opacity-50">
                    Confirm next school year
                </button>
                <?php if ($pastRolloverYears): ?>
                <button type="button" id="open-undo-rollover-modal" class="btn btn-secondary mt-0"
                    <?= $canUndoRollover ? '' : 'disabled aria-disabled="true"' ?>>
                    Undo school year
                </button>
                <?php endif; ?>
                <span class="text-xs text-slate-500">Reads the preview fingerprint and commits one transaction.</span>
            </div>
            <?php if ($pastRolloverYears): ?>
            <p class="mt-3 text-xs text-slate-500">
                <?php if ($canUndoRollover): ?>
                Undo school year restores the saved placements from the previous school year and returns the active school year to <?= $escape($previousSchoolYear) ?>. Grades and audit history remain preserved.
                <?php else: ?>
                Undo school year is unavailable while <?= $escape($currentSchoolYear) ?> is the current school year.
                <?php endif; ?>
            </p>
            <?php endif; ?>
        </form>
    </div>
    <?php endif; ?>
</div>
</section>

<?php if ($pastRolloverYears && $canUndoRollover): ?>
<div id="undo-rollover-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-950/60 p-5"
    role="dialog" aria-modal="true" aria-labelledby="undo-rollover-title" aria-describedby="undo-rollover-copy">
    <form id="undo-rollover-form" action="undo-school-year-rollover.php" method="post" class="card w-full max-w-md p-6 shadow-2xl">
        <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="expected_school_year" value="<?= $escape($activeSchoolYear) ?>">
        <h2 id="undo-rollover-title" class="text-xl font-black text-slate-900 dark:text-white">Undo school year?</h2>
        <p id="undo-rollover-copy" class="mt-2 text-sm leading-6 text-slate-600 dark:text-slate-300">Choose the school year to restore. To protect records, school years must be undone newest first.</p>
        <label class="mt-5 block text-sm font-bold text-slate-700 dark:text-slate-200">School year to restore
            <select name="target_school_year" required class="mt-2 block w-full rounded-xl border border-slate-300 bg-white px-4 py-3 dark:border-slate-700 dark:bg-slate-900">
                <?php foreach ($pastRolloverYears as $pastRolloverYear): $yearOption=(string)$pastRolloverYear['SCHOOL_YEAR']; $isLatestEligible=$yearOption===$previousSchoolYear; ?>
                <option value="<?= $escape($yearOption) ?>" <?= $isLatestEligible ? 'selected' : 'disabled' ?>><?= $escape($yearOption) ?><?= $isLatestEligible ? ' — available to restore' : ' — undo newer rollovers first' ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="mt-4 block text-sm font-bold text-slate-700 dark:text-slate-200">Administrator password
            <input type="password" name="current_password" required autocomplete="current-password" class="mt-2 block w-full rounded-xl border border-slate-300 bg-white px-4 py-3 dark:border-slate-700 dark:bg-slate-900">
        </label>
        <p class="mt-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm font-bold text-amber-800 dark:border-amber-900/60 dark:bg-amber-900/30 dark:text-amber-200">This restores saved student placements and makes the selected year active again. Grades and audit history stay preserved.</p>
        <div class="mt-5 flex flex-wrap justify-end gap-3">
            <button type="button" id="cancel-undo-rollover" class="btn btn-secondary">Cancel</button>
            <button type="submit" id="confirm-undo-rollover" class="btn btn-danger">Undo school year</button>
        </div>
    </form>
</div>
<?php endif; ?>

<script>
    const undoRolloverButton = document.getElementById('open-undo-rollover-modal');
    const undoRolloverModal = document.getElementById('undo-rollover-modal');
    const closeUndoRolloverModal = () => {
        if (!undoRolloverModal) return;
        undoRolloverModal.classList.replace('flex', 'hidden');
        undoRolloverButton?.focus();
    };

    if (undoRolloverButton && undoRolloverModal) {
        undoRolloverButton.addEventListener('click', () => {
            undoRolloverModal.classList.replace('hidden', 'flex');
            undoRolloverModal.querySelector('input[name="current_password"]')?.focus();
        });
        document.getElementById('cancel-undo-rollover')?.addEventListener('click', closeUndoRolloverModal);
        undoRolloverModal.addEventListener('click', event => {
            if (event.target === undoRolloverModal) closeUndoRolloverModal();
        });
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape' && !undoRolloverModal.classList.contains('hidden')) {
                closeUndoRolloverModal();
            }
        });
    }

    const scheduleToggleButton = document.getElementById('toggle-schedule-btn');
    const schedulePanel = document.getElementById('schedule-panel');
    const rolloverWorkflow = document.getElementById('rollover-workflow');
    const backToSchoolYearButton = document.getElementById('back-to-school-year');
    const schoolYearPageTitle = document.getElementById('school-year-page-title');
    const schoolYearPageCopy = document.getElementById('school-year-page-copy');
    const schoolBreakButton = document.getElementById('toggle-school-break');
    const schoolBreakForm = document.getElementById('school-break-form');
    const gradeScheduleButton = document.getElementById('toggle-grade-schedule');
    const gradeScheduleForm = document.getElementById('grade-schedule-form');

    schoolBreakButton?.addEventListener('click', () => {
        const opening = schoolBreakForm?.classList.contains('hidden');
        schoolBreakForm?.classList.toggle('hidden', !opening);
        schoolBreakButton.setAttribute('aria-expanded', String(opening));
        if (opening) schoolBreakForm?.querySelector('input[name="start_date"]')?.focus();
    });

    gradeScheduleButton?.addEventListener('click', () => {
        const opening = gradeScheduleForm?.classList.contains('hidden');
        gradeScheduleForm?.classList.toggle('hidden', !opening);
        gradeScheduleButton.setAttribute('aria-expanded', String(opening));
        if (opening) gradeScheduleForm?.querySelector('input[name="calendar_date"]')?.focus();
    });

    // Keep the save button label in sync with the chosen class type and catch
    // invalid Saturday/grade choices before the page reloads.
    const gradeScheduleDate = document.getElementById('grade-schedule-date');
    const gradeScheduleType = document.getElementById('grade-schedule-type');
    const gradeScheduleError = document.getElementById('grade-schedule-error');
    const gradeScheduleSubmit = document.getElementById('grade-schedule-submit');
    const syncGradeScheduleLabel = () => {
        if (gradeScheduleSubmit) {
            gradeScheduleSubmit.textContent = gradeScheduleType?.value === 'saturday_class'
                ? 'Save Saturday class'
                : 'Save remedial class';
        }
    };
    syncGradeScheduleLabel();
    gradeScheduleType?.addEventListener('change', syncGradeScheduleLabel);

    if (gradeScheduleForm && gradeScheduleSubmit) {
        const showGradeScheduleError = message => {
            if (!gradeScheduleError) return;
            gradeScheduleError.textContent = message;
            gradeScheduleError.classList.remove('hidden');
        };
        gradeScheduleForm.addEventListener('input', () => gradeScheduleError?.classList.add('hidden'));
        gradeScheduleForm.addEventListener('submit', event => {
            gradeScheduleError?.classList.add('hidden');
            const chosenDate = gradeScheduleDate?.value ?? '';
            // A plain YYYY-MM-DD string is parsed as UTC; explicit local
            // midnight keeps the weekday check aligned with the field.
            const isSaturday = chosenDate !== '' && new Date(chosenDate + 'T00:00:00').getDay() === 6;
            if (!isSaturday) {
                event.preventDefault();
                showGradeScheduleError('Choose a Saturday date. Remedial and Saturday classes are only scheduled on Saturdays.');
                gradeScheduleDate?.focus();
                return;
            }
            if (!gradeScheduleForm.querySelector('input[name="grades[]"]:checked')) {
                event.preventDefault();
                showGradeScheduleError('Choose at least one eligible grade level.');
                gradeScheduleForm.querySelector('input[name="grades[]"]')?.focus();
                return;
            }
            gradeScheduleSubmit.disabled = true;
            gradeScheduleSubmit.textContent = 'Saving…';
        });
    }

    if (scheduleToggleButton && schedulePanel) {
        const setSchedulePanel = (open, updateUrl = true) => {
            schedulePanel.hidden = !open;
            scheduleToggleButton.setAttribute('aria-expanded', String(open));
            scheduleToggleButton.classList.toggle('schedule-toggle-active', open);
            scheduleToggleButton.classList.toggle('hidden', open);
            backToSchoolYearButton?.classList.toggle('hidden', !open);
            if (rolloverWorkflow) rolloverWorkflow.hidden = open;
            if (schoolYearPageTitle) schoolYearPageTitle.textContent = open ? 'Schedule & Holidays' : 'End-of-School-Year Rollover';
            if (schoolYearPageCopy) schoolYearPageCopy.textContent = open
                ? 'Configure attendance dates, holidays, suspensions, and school breaks.'
                : 'Review Grade 10 strand choices, then confirm the next school year. Nothing changes until an administrator confirms Step 2.';
            if (!updateUrl) return;
            const url = new URL(window.location.href);
            if (open) url.searchParams.set('view', 'schedule');
            else url.searchParams.delete('view');
            history.replaceState(null, '', url);
        };

        scheduleToggleButton.addEventListener('click', () => {
            setSchedulePanel(schedulePanel.hidden);
        });
        backToSchoolYearButton?.addEventListener('click', () => setSchedulePanel(false));
    }

    const stickyNav = document.getElementById('sticky-step-nav');
    const stickySentinel = document.getElementById('sticky-sentinel');
    const stepNavButtons = Array.from(document.querySelectorAll('.step-nav-btn'));
    const stepSections = Array.from(document.querySelectorAll('.step-section'));
    const topbar = document.querySelector('.app-topbar');

    if (stickyNav && stickySentinel && stepNavButtons.length && stepSections.length) {
        const fixedHeaderHeight = () => topbar ? topbar.getBoundingClientRect().height : 0;
        const stickyOffset = () => fixedHeaderHeight() + stickyNav.getBoundingClientRect().height + 16;

        const setActiveStep = (stepId) => {
            stepNavButtons.forEach((button) => {
                const isActive = button.dataset.target === '#' + stepId;
                button.setAttribute('aria-current', isActive ? 'step' : 'false');
                button.classList.toggle('bg-blue-600', isActive);
                button.classList.toggle('text-white', isActive);
            });
        };

        const stickyObserver = new IntersectionObserver(([entry]) => {
            const isPinned = !entry.isIntersecting;
            stickyNav.classList.toggle('shadow-md', isPinned);
        }, {
            rootMargin: `-${fixedHeaderHeight()}px 0px 0px 0px`,
            threshold: 0,
        });
        stickyObserver.observe(stickySentinel);

        stepNavButtons.forEach((button) => {
            button.addEventListener('click', () => {
                const target = document.querySelector(button.dataset.target);
                if (!target) return;

                const destination = window.scrollY + target.getBoundingClientRect().top - stickyOffset();
                setActiveStep(target.id);
                window.scrollTo({ top: Math.max(0, destination), behavior: 'smooth' });
                history.replaceState(null, '', button.dataset.target);
            });
        });

        let stepObserver;
        const observeSteps = () => {
            stepObserver?.disconnect();
            const activationLine = Math.min(stickyOffset(), Math.max(0, window.innerHeight - 1));
            const lowerMargin = Math.max(0, window.innerHeight - activationLine - 1);
            stepObserver = new IntersectionObserver((entries) => {
                entries.forEach((entry) => {
                    if (entry.isIntersecting) setActiveStep(entry.target.id);
                });
            }, {
                rootMargin: `-${activationLine}px 0px -${lowerMargin}px 0px`,
                threshold: 0,
            });
            stepSections.forEach((section) => stepObserver.observe(section));
        };

        observeSteps();
        window.addEventListener('resize', observeSteps);
        setActiveStep(window.location.hash.replace('#', '') || 'step-2');
    }

    // Step 1 section accordion. The chevron rotation is driven by aria-expanded
    // so the visual state and accessibility state never drift apart.
    function toggleSectionDropdown(button) {
        const panelId = button.getAttribute('aria-controls');
        const panel = panelId ? document.getElementById(panelId) : null;
        if (!panel) return;
        const willOpen = panel.classList.contains('hidden');
        panel.classList.toggle('hidden', !willOpen);
        panel.hidden = !willOpen;
        button.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
    }

    (() => {
        const modal = document.getElementById('strand-assignment-modal');
        const choicesForm = document.getElementById('rollover-choices-form');
        const confirmationForm = document.getElementById('rollover-form');
        const sectionFilter = document.getElementById('strand-section-filter');
        const studentSearch = document.getElementById('strand-student-search');
        const emptySearchResults = document.getElementById('strand-student-empty');
        const selectionCount = document.getElementById('strand-selection-count');
        const applyButton = document.getElementById('apply-strand-selection');
        const selectVisibleButton = document.getElementById('select-visible-strand-students');
        const title = document.getElementById('strand-assignment-title');
        const copy = document.getElementById('strand-assignment-copy');
        let targetStrand = '';
        if (!modal || !sectionFilter || !applyButton) return;

        const choices = () => Array.from(document.querySelectorAll('[data-strand-choice]'));
        const students = () => Array.from(modal.querySelectorAll('[data-strand-student]'));
        const choiceFor = studentId => choices().find(input => input.dataset.studentId === studentId);
        const syncConfirmationChoices = () => {
            if (!confirmationForm) return;
            confirmationForm.querySelectorAll('input[name^="strand_choices["]').forEach(input => {
                const studentId = input.name.slice('strand_choices['.length, -1);
                input.value = choiceFor(studentId)?.value || '';
            });
            document.querySelectorAll('select[form="rollover-choices-form"][name^="outcomes["]').forEach(select => {
                const existing = Array.from(confirmationForm.querySelectorAll('input[type="hidden"]')).find(input => input.name === select.name);
                if (select.value !== 'Retained') { existing?.remove(); return; }
                const input = existing || Object.assign(document.createElement('input'), { type: 'hidden', name: select.name });
                input.value = 'Retained';
                if (!existing) confirmationForm.append(input);
            });
            confirmationForm.querySelectorAll('input[name^="honor_sections["]').forEach(input => input.remove());
            document.querySelectorAll('select[form="rollover-choices-form"][name^="honor_sections["]').forEach(select => {
                if (!select.value) return;
                const input = Object.assign(document.createElement('input'), { type: 'hidden', name: select.name, value: select.value });
                confirmationForm.append(input);
            });
        };
        document.querySelectorAll('select[form="rollover-choices-form"][name^="honor_sections["]').forEach(select => select.addEventListener('change', syncConfirmationChoices));
        const selectedLabel = value => value === 'Academic' ? 'Academic' : (value === 'Techpro' ? 'Techpro' : 'Pending');
        const refreshBadges = () => {
            choices().forEach(choice => {
                const badge = modal.querySelector(`[data-current-strand="${choice.dataset.studentId}"]`);
                if (!badge) return;
                const value = choice.value;
                badge.textContent = selectedLabel(value);
                badge.className = value === 'Academic'
                    ? 'shrink-0 rounded-full bg-blue-100 px-2 py-1 text-xs font-bold text-blue-700 dark:bg-blue-500/15 dark:text-blue-300'
                    : (value === 'Techpro'
                        ? 'shrink-0 rounded-full bg-violet-100 px-2 py-1 text-xs font-bold text-violet-700 dark:bg-violet-500/15 dark:text-violet-300'
                        : 'shrink-0 rounded-full bg-slate-100 px-2 py-1 text-xs font-bold text-slate-600 dark:bg-slate-800 dark:text-slate-300');
            });
            ['Academic', 'Techpro'].forEach(strand => {
                const count = choices().filter(choice => choice.value === strand).length;
                document.querySelectorAll(`[data-strand-count="${strand}"]`).forEach(badge => {
                    badge.textContent = String(count);
                });
            });
        };
        const refreshSelectionCount = () => {
            const count = students().filter(input => input.checked).length;
            selectionCount.textContent = `${count} learner${count === 1 ? '' : 's'} selected`;
            applyButton.textContent = targetStrand ? `Assign selected to ${targetStrand}` : 'Assign selected learners';
        };
        const filterStudents = () => {
            const section = sectionFilter.value.trim().toLocaleLowerCase();
            const search = (studentSearch?.value || '').trim().toLocaleLowerCase();
            const rows = Array.from(modal.querySelectorAll('[data-strand-student-row]'));
            let visibleCount = 0;
            rows.forEach(row => {
                const rowSection = (row.dataset.section || '').trim().toLocaleLowerCase();
                const rowSearch = (row.dataset.search || '').trim().toLocaleLowerCase();
                const matchesSection = section === '' || rowSection === section;
                const matchesSearch = search === '' || rowSearch.includes(search);
                const shouldHide = !matchesSection || !matchesSearch;
                // These rows use Tailwind's `flex` display class. Applying the
                // `hidden` utility as well as the HTML property prevents that
                // display rule from overriding the section filter.
                row.hidden = shouldHide;
                row.classList.toggle('hidden', shouldHide);
                if (!shouldHide) visibleCount++;
            });
            if (emptySearchResults) emptySearchResults.hidden = visibleCount > 0;
        };
        const closeModal = () => {
            modal.classList.add('hidden');
            modal.classList.remove('flex');
            document.querySelector(`[data-open-strand-modal="${targetStrand}"]`)?.focus();
        };
        document.querySelectorAll('[data-open-strand-modal]').forEach(button => button.addEventListener('click', () => {
            targetStrand = button.dataset.openStrandModal || '';
            title.textContent = `Assign Grade 11 ${targetStrand}`;
            copy.textContent = `Select Grade 10 learners for the ${targetStrand} strand. You can filter by their current Grade 10 section.`;
            sectionFilter.value = '';
            if (studentSearch) studentSearch.value = '';
            students().forEach(input => {
                input.checked = choiceFor(input.value)?.value === targetStrand;
            });
            filterStudents();
            refreshSelectionCount();
            refreshBadges();
            modal.classList.remove('hidden');
            modal.classList.add('flex');
            if (studentSearch) studentSearch.focus(); else sectionFilter.focus();
        }));
        sectionFilter.addEventListener('change', filterStudents);
        studentSearch?.addEventListener('input', filterStudents);
        modal.addEventListener('change', event => {
            if (event.target.matches('[data-strand-student]')) refreshSelectionCount();
        });
        selectVisibleButton?.addEventListener('click', () => {
            modal.querySelectorAll('[data-strand-student-row]').forEach(row => {
                if (!row.hidden) row.querySelector('[data-strand-student]').checked = true;
            });
            refreshSelectionCount();
        });
        applyButton.addEventListener('click', () => {
            students().filter(input => input.checked).forEach(input => {
                const choice = choiceFor(input.value);
                if (choice) choice.value = targetStrand;
            });
            refreshBadges();
            closeModal();
            // Keep the final confirmation form in sync, then rebuild the
            // preview so the chosen Grade 10 destination and
            // any honor-section selector reflect the updated strand choices.
            syncConfirmationChoices();
            document.querySelectorAll('select[form="rollover-choices-form"][name^="honor_sections["]').forEach(select => {
                const destination = select.name.slice('honor_sections['.length, -1);
                if (destination === '11|Academic' || destination === '11|Techpro') {
                    const strand = destination.slice('11|'.length);
                    const hasSelectedHonor = choices().some(choice => choice.dataset.manualHonor === 'true' && choice.value === strand);
                    select.disabled = !hasSelectedHonor;
                }
            });
            if (choicesForm) window.requestAnimationFrame(() => choicesForm.requestSubmit());
        });
        modal.querySelectorAll('[data-close-strand-modal]').forEach(button => button.addEventListener('click', closeModal));
        modal.addEventListener('click', event => { if (event.target === modal) closeModal(); });
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape' && !modal.classList.contains('hidden')) closeModal();
        });
        refreshBadges();
        syncConfirmationChoices();
        document.querySelectorAll('select[form="rollover-choices-form"][name^="outcomes["]').forEach(select => {
            select.addEventListener('change', syncConfirmationChoices);
        });
        syncConfirmationChoices();
    })();

</script>
<?php adminFoot(); ?>
