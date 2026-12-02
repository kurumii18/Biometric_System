<?php
require_once __DIR__ . '/../includes/icons.php';
require_once __DIR__ . '/../includes/ui.php';

function adminHead(string $title): void { ?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars($title) ?> | Biometric</title>
    <script src="../js/theme.js?v=<?= (int) @filemtime(__DIR__ . '/../js/theme.js') ?>"></script>
    <link rel="stylesheet" href="../css/tailwind.css?v=<?= (int) @filemtime(__DIR__ . '/../css/tailwind.css') ?>">
    <link rel="stylesheet" href="../css/theme.css?v=<?= (int) @filemtime(__DIR__ . '/../css/theme.css') ?>">
    <style>
        :root {
            --maruhat-blue: #1f4f91;
            --maruhat-blue-deep: #102e5e;
            --maruhat-green: #27794a;
            --maruhat-gold: #d8a52d;
            --maruhat-red: #d94135;
        }

        body {
            background: radial-gradient(circle at 92% -8%, rgb(216 165 45 / .14), transparent 28rem), radial-gradient(circle at 42% 0%, rgb(31 79 145 / .09), transparent 36rem), #f5f8f5 !important;
        }

        select {
            padding-right: 3rem !important;
        }

        a[href="add-student.php"]::before {
            content: '+';
            margin-right: .4rem;
            font-size: 1.1em;
        }

        main :is(a, button).bg-blue-600 {
            background-color: var(--maruhat-blue) !important;
            box-shadow: 0 1px 2px rgb(15 23 42 / .12);
            transition: background-color .15s, box-shadow .15s, transform .15s;
        }

        main :is(a, button).bg-blue-600:hover {
            background-color: var(--maruhat-blue-deep) !important;
            box-shadow: 0 8px 18px rgb(31 79 145 / .24);
            transform: translateY(-1px);
        }

        main :is(a, button).bg-blue-600:focus-visible {
            outline: 0;
            box-shadow: 0 0 0 4px rgb(191 219 254), 0 8px 18px rgb(31 79 145 / .24);
        }

        .table-filter-bar {
            border: 1px solid #d7e5da;
            border-radius: .5rem;
            background: linear-gradient(135deg, #fbfdfb, #f1f7f2);
            padding: 1rem;
        }

        .table-filter-control {
            min-width: 0;
        }

        .table-filter-control :is(input, select) {
            box-shadow: 0 1px 2px rgb(15 23 42 / .04);
        }

        .table-filter-reset {
            align-self: end;
            border: 1px solid #9fc7ad;
            border-radius: .75rem;
            padding: .75rem 1rem;
            font-size: .875rem;
            font-weight: 700;
            color: #21623e;
            background: #edf8f0;
            box-shadow: 0 1px 2px rgb(39 121 74 / .08);
            transition: background-color .15s, box-shadow .15s;
        }

        .table-filter-reset:hover {
            background: #dff2e4;
            box-shadow: 0 4px 10px rgb(39 121 74 / .14);
        }

        .table-filter-reset:focus-visible {
            outline: 0;
            box-shadow: 0 0 0 4px #bfdbfe;
        }

        [data-admin-nav] {
            background: linear-gradient(165deg, var(--maruhat-blue-deep), var(--maruhat-blue) 58%, #17396e) !important;
            border-right: 3px solid var(--maruhat-gold);
        }

        [data-admin-nav] a.bg-blue-600 {
            background: linear-gradient(100deg, #2d6fbd, var(--maruhat-green)) !important;
            box-shadow: inset 4px 0 var(--maruhat-gold), 0 10px 20px rgb(7 28 63 / .3) !important;
        }

        [data-admin-nav] a:not(.bg-blue-600):hover {
            background: rgb(255 255 255 / .11) !important;
        }

        [data-admin-nav] img {
            box-shadow: 0 0 0 2px rgb(216 165 45 / .72), 0 8px 18px rgb(0 0 0 / .25);
        }

        [data-admin-overlay] {
            opacity: 0;
            pointer-events: none;
            transition: opacity .3s cubic-bezier(.22, 1, .36, 1);
        }

        @media (prefers-reduced-motion: reduce) {
            [data-admin-nav], [data-admin-nav] > *, [data-admin-overlay] { transition: none !important; }
        }

        main {
            min-height: 100vh;
            background: radial-gradient(circle at 100% 14%, rgb(216 165 45 / .22), transparent 22rem), radial-gradient(circle at 8% 88%, rgb(39 121 74 / .18), transparent 28rem), linear-gradient(135deg, #e8f1fd 0%, #eef8f0 50%, #fff8e7 100%);
        }

        main>header {
            position: relative;
            border-bottom-color: #c8dceb !important;
            box-shadow: 0 3px 14px rgb(31 79 145 / .06);
        }

        main>header::after {
            position: absolute;
            right: 0;
            bottom: -2px;
            left: 0;
            height: 2px;
            content: '';
            background: linear-gradient(90deg, var(--maruhat-blue), var(--maruhat-green), var(--maruhat-gold));
        }

        .maruhat-dashboard-hero {
            position: relative;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            justify-content: center;
            gap: 1rem;
            border: 1px solid #c5dcef;
            border-radius: 1.25rem;
            padding: 2rem;
            color: #fff;
            background: linear-gradient(118deg, var(--maruhat-blue-deep), var(--maruhat-blue) 58%, var(--maruhat-green));
            box-shadow: 0 18px 34px rgb(16 46 94 / .19);
        }

        .maruhat-dashboard-hero::after {
            position: absolute;
            top: -5rem;
            right: -3rem;
            width: 17rem;
            height: 17rem;
            content: '';
            border: 18px solid rgb(255 255 255 / .12);
            border-radius: 9999px;
            box-shadow: 0 0 0 18px rgb(216 165 45 / .16);
        }

        .maruhat-dashboard-hero>* {
            position: relative;
            z-index: 1;
        }

        .maruhat-eyebrow {
            color: #fde9a7;
            letter-spacing: .16em;
        }

        .maruhat-stat {
            border-top: 4px solid var(--maruhat-blue);
            box-shadow: 0 10px 22px rgb(15 23 42 / .06);
        }

        .maruhat-stat:nth-child(2) {
            border-top-color: var(--maruhat-green);
        }

        .maruhat-stat:nth-child(3) {
            border-top-color: var(--maruhat-gold);
        }

        @media (min-width: 1024px) {
            [data-admin-nav] {
                flex: 0 0 16rem;
                min-width: 16rem;
                transition: flex-basis .32s cubic-bezier(.22, 1, .36, 1), width .32s cubic-bezier(.22, 1, .36, 1), min-width .32s cubic-bezier(.22, 1, .36, 1), padding .32s cubic-bezier(.22, 1, .36, 1), transform .32s cubic-bezier(.22, 1, .36, 1);
                will-change: transform, flex-basis;
            }

            [data-admin-nav] > * { opacity: 1; transition: opacity .18s ease; }

            [data-admin-nav].desktop-collapsed {
                width: 0 !important;
                min-width: 0;
                flex-basis: 0;
                padding-left: 0 !important;
                padding-right: 0 !important;
                overflow: hidden !important;
            }

            [data-admin-nav].desktop-collapsed>* {
                opacity: 0;
                pointer-events: none;
            }
        }

        @media (max-width: 639px) {
            main>header p {
                line-height: 1.35;
            }

            .table-filter-bar {
                padding: .875rem;
            }

            .table-filter-bar>div:first-child {
                align-items: stretch;
                flex-direction: column;
            }

            .table-filter-reset {
                width: 100%;
            }

            main .overflow-x-auto {
                -webkit-overflow-scrolling: touch;
                overscroll-behavior-x: contain;
            }

            main .overflow-x-auto>table {
                min-width: 760px;
            }
        }
    </style>
</head>

<body class="overflow-x-hidden bg-slate-50 text-slate-800">
    <?php }

function adminSidebar(string $active, string $title, string $subtitle = '', string $actions = ''): void {
    // The canonical six-item navigation lives in includes/site-nav.php so the
    // sidebar and any future admin shell share one source of truth.
    $items = require __DIR__ . '/../includes/site-nav.php';
    $section = match ($active) {
        'teachers' => 'Teachers',
        'students' => 'Students',
        'attendance' => 'Attendance',
        'rollover' => 'School year',
        'settings' => 'Settings',
        default => 'Dashboard',
    };
    $crumbs = [['label' => 'Dashboard']];
    if ($active !== 'dashboard') {
        $crumbs = [['label' => 'Dashboard', 'href' => 'home.php'], ['label' => $section]];
        if ($title !== $section) {
            $crumbs[] = ['label' => $title];
        }
    }
    $toast = $_SESSION['toast']['message'] ?? null;
    $toastType = $_SESSION['toast']['type'] ?? 'success';
    $toastClass = $toastType === 'error' ? 'bg-rose-600' : 'bg-emerald-600';
    $toastPosition = $_SESSION['toast']['position'] ?? '';
    $toastPositionClass = $toastPosition === 'top-center'
        ? 'top-5 left-1/2 -translate-x-1/2'
        : 'bottom-5 right-5';
    unset($_SESSION['toast']);
?>
    <div class="min-w-0 lg:flex">
        <aside data-admin-nav
            class="fixed inset-y-0 left-0 z-40 flex w-64 -translate-x-full flex-col overflow-y-auto bg-slate-950 px-0 py-4 text-slate-200 transition-transform duration-300 ease-in-out will-change-transform motion-reduce:transition-none lg:sticky lg:top-0 lg:h-screen lg:translate-x-0">
            <a href="home.php" class="mb-6 flex items-center gap-3 px-6 text-base font-bold text-white">
                <img src="../image/logo.png" alt="Maruhat National High School logo"
                    class="h-9 w-9 rounded-lg bg-white object-contain p-0.5 shadow-sm">
                <span>Biometric<span class="text-blue-400">.</span><span
                        class="block text-[11px] font-normal leading-tight text-slate-400">Attendance system</span></span>
            </a>
            <nav class="flex w-full flex-col gap-1" aria-label="Admin navigation">
                <?php foreach ($items as $item): ?>
                <a href="<?= $item['url'] ?>" <?= $active === $item['key'] ? 'aria-current="page"' : '' ?>
                    class="flex w-full items-center gap-4 rounded-lg px-6 py-4 text-base transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white/80 <?= $active === $item['key'] ? 'bg-blue-600 font-black text-white shadow-md' : 'font-bold text-slate-300 hover:bg-slate-800 hover:text-white' ?>">
                    <span class="grid h-6 w-6 shrink-0 place-items-center"><?= icon($item['icon'], 'w-6 h-6 shrink-0') ?></span>
                    <span class="min-w-0 truncate"><?= htmlspecialchars($item['label']) ?></span>
                </a>
                <?php endforeach; ?>
            </nav>
            <a href="../common/logout.php"
                class="mt-auto flex w-full items-center gap-4 border-t border-slate-800/80 px-6 py-4 text-base font-bold text-red-500 transition hover:bg-red-500/10 hover:text-red-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-red-400/80">
                <?= icon('log-out', 'w-6 h-6 shrink-0') ?><span>Sign out</span>
            </a>
        </aside>

        <div data-admin-overlay class="fixed inset-0 z-30 hidden bg-slate-950/50 lg:hidden"></div>

        <main class="min-w-0 flex-1">
            <?php ui_topbar($crumbs, $subtitle, $actions, 'data-admin-menu'); ?>

            <div data-app-content class="w-full p-5 lg:p-7">
                <?php if ($toast): ?>
                <div data-auto-toast
                    class="fixed <?= $toastPositionClass ?> z-50 rounded-lg <?= $toastClass ?> px-5 py-4 font-bold text-white shadow-xl transition-all duration-300"
                    role="status"><?= htmlspecialchars($toast) ?></div>
                <?php endif; ?>
                <?php }

function adminFoot(): void { ?>
            </div>
        </main>
    </div>
    <script>
        const nav = document.querySelector('[data-admin-nav]');
        const overlay = document.querySelector('[data-admin-overlay]');
        const menuButton = document.querySelector('[data-admin-menu]');
        const adminDesktop = window.matchMedia('(min-width: 1024px)');
        const adminMenuStorageKey = 'biometric-admin-navigation-collapsed';
        let adminOverlayTimer = null;

        function setAdminOverlay(open) {
            if (!overlay) return;
            window.clearTimeout(adminOverlayTimer);
            if (open && !adminDesktop.matches) {
                overlay.classList.remove('hidden');
                requestAnimationFrame(() => {
                    overlay.style.opacity = '1';
                    overlay.style.pointerEvents = 'auto';
                });
                return;
            }
            overlay.style.opacity = '0';
            overlay.style.pointerEvents = 'none';
            if (adminDesktop.matches) {
                overlay.classList.add('hidden');
                return;
            }
            adminOverlayTimer = window.setTimeout(() => overlay.classList.add('hidden'), 320);
        }

        function setMenuButtonState(open) {
            menuButton?.setAttribute('aria-expanded', String(open));
            menuButton?.setAttribute('title', open ? 'Hide navigation' : 'Show navigation');
            menuButton?.setAttribute('aria-label', open ? 'Hide navigation' : 'Show navigation');
        }

        function savedAdminNavigationIsCollapsed() {
            try {
                return localStorage.getItem(adminMenuStorageKey) === 'true';
            } catch (_) {
                return false;
            }
        }

        function saveAdminNavigation(collapsed) {
            try {
                localStorage.setItem(adminMenuStorageKey, String(collapsed));
            } catch (_) {
                /* Browser storage is optional. */ }
        }

        function toggleNavigation(open) {
            if (adminDesktop.matches) {
                nav?.classList.toggle('desktop-collapsed', !open);
                setAdminOverlay(false);
                saveAdminNavigation(!open);
                setMenuButtonState(open);
                return;
            }
            nav?.classList.remove('desktop-collapsed');
            nav?.classList.toggle('-translate-x-full', !open);
            setAdminOverlay(open);
            setMenuButtonState(open);
        }

        function syncNavigationForViewport() {
            if (adminDesktop.matches) {
                const open = !savedAdminNavigationIsCollapsed();
                nav?.classList.toggle('desktop-collapsed', !open);
                setAdminOverlay(false);
                setMenuButtonState(open);
                return;
            }
            nav?.classList.remove('desktop-collapsed');
            nav?.classList.add('-translate-x-full');
            setAdminOverlay(false);
            setMenuButtonState(false);
        }

        syncNavigationForViewport();
        menuButton?.addEventListener('click', () => {
            const open = adminDesktop.matches ?
                nav?.classList.contains('desktop-collapsed') :
                nav?.classList.contains('-translate-x-full');
            toggleNavigation(Boolean(open));
        });
        overlay?.addEventListener('click', () => toggleNavigation(false));
        adminDesktop.addEventListener('change', syncNavigationForViewport);
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape') toggleNavigation(false);
        });

        const clock = document.getElementById('clock');
        if (clock) {
            const tick = () => {
                clock.textContent = new Date().toLocaleString([], {
                    dateStyle: 'medium',
                    timeStyle: 'short'
                });
            };
            tick();
            setInterval(tick, 60000);
        }

        document.querySelectorAll('[data-auto-toast]').forEach(toast => {
            setTimeout(() => {
                toast.classList.add('translate-y-3', 'opacity-0');
                setTimeout(() => toast.remove(), 300);
            }, 4000);
        });

        // A successful mobile scan is relevant on every admin page, not only
        // on the Dashboard. The first response establishes the baseline, then
        // each newly saved attendance event shows one top-center success toast.
        if (!window.__adminScanNotificationsStarted) {
            window.__adminScanNotificationsStarted = true;
            let latestScanEventKey = null;
            let scanNotificationsReady = false;
            const scanNotificationStorageKey = 'biometric-last-attendance-notification';
            const activeScanToastStorageKey = 'biometric-active-attendance-toast';
            const lastNotifiedEvent = () => {
                try { return sessionStorage.getItem(scanNotificationStorageKey) || ''; }
                catch (_) { return ''; }
            };
            const rememberNotifiedEvent = eventKey => {
                try { sessionStorage.setItem(scanNotificationStorageKey, eventKey); }
                catch (_) { /* Browser storage is optional. */ }
            };
            const clearActiveScanToast = () => {
                try { sessionStorage.removeItem(activeScanToastStorageKey); }
                catch (_) { /* Browser storage is optional. */ }
            };

            const showAttendanceSuccessToast = (scan, lifetime = 8000, saveForNextPage = true) => {
                document.querySelector('[data-attendance-success-toast]')?.remove();
                if (saveForNextPage) {
                    try {
                        sessionStorage.setItem(activeScanToastStorageKey, JSON.stringify({
                            scan,
                            expiresAt: Date.now() + lifetime
                        }));
                    } catch (_) { /* Browser storage is optional. */ }
                }
                const toast = document.createElement('div');
                toast.dataset.attendanceSuccessToast = 'true';
                toast.className = 'fixed left-1/2 top-5 z-[60] flex max-w-[calc(100vw-2.5rem)] -translate-x-1/2 items-center gap-3 rounded-2xl bg-emerald-600 px-4 py-3 text-white shadow-2xl ring-1 ring-emerald-200/70 transition-all duration-300';
                // Use inline placement too: this remains centered even when a
                // browser has an older cached Tailwind stylesheet.
                toast.style.left = '50%';
                toast.style.top = '1.25rem';
                toast.style.transform = 'translateX(-50%)';
                toast.style.zIndex = '60';
                toast.setAttribute('role', 'status');
                toast.setAttribute('aria-live', 'polite');

                const photo = document.createElement('img');
                photo.className = 'h-14 w-14 shrink-0 rounded-xl border-2 border-white/60 bg-emerald-800 object-cover';
                photo.alt = '';
                const fallbackPhoto = '../image/logo.png';
                const imagePath = String(scan.imagePath || '');
                photo.src = /^https?:\/\//i.test(imagePath)
                    ? imagePath
                    : (imagePath ? '../' + imagePath.replace(/^\/+/, '') : fallbackPhoto);
                photo.onerror = () => { photo.onerror = null; photo.src = fallbackPhoto; };

                const copy = document.createElement('div');
                copy.className = 'min-w-0 pr-1';
                const title = document.createElement('p');
                title.className = 'text-xs font-bold uppercase tracking-wide text-emerald-100';
                title.textContent = (scan.actionLabel || 'Attendance') + ' recorded';
                const name = document.createElement('p');
                name.className = 'mt-0.5 truncate text-base font-black text-white';
                name.textContent = scan.studentName || 'Student';
                const success = document.createElement('p');
                success.className = 'mt-0.5 text-xs font-medium text-emerald-100';
                success.textContent = 'Attendance recorded successfully';
                copy.append(title, name, success);
                toast.append(photo, copy);
                document.body.appendChild(toast);

                setTimeout(() => {
                    toast.classList.add('translate-y-3', 'opacity-0');
                    setTimeout(() => {
                        toast.remove();
                        clearActiveScanToast();
                    }, 300);
                }, lifetime);
            };

            // Keep a currently visible scan toast when the administrator
            // navigates from Dashboard to Students, Settings, and other pages.
            try {
                const activeToast = JSON.parse(sessionStorage.getItem(activeScanToastStorageKey) || 'null');
                const remaining = Number(activeToast?.expiresAt || 0) - Date.now();
                if (activeToast?.scan && remaining > 0) {
                    showAttendanceSuccessToast(activeToast.scan, remaining, false);
                } else if (activeToast) {
                    clearActiveScanToast();
                }
            } catch (_) { clearActiveScanToast(); }

            const pollAttendanceNotification = () => {
                fetch('get-scan-notification.php', { cache: 'no-store' })
                    .then(response => response.ok ? response.json() : null)
                    .then(data => {
                        const scan = data?.latestScan;
                        const nextKey = scan?.eventKey || null;
                        const newlyObserved = scanNotificationsReady && nextKey !== latestScanEventKey;
                        const recentlyMissedOnLoad = !scanNotificationsReady && scan?.isRecent && nextKey !== lastNotifiedEvent();
                        if (scan && nextKey && (newlyObserved || recentlyMissedOnLoad)) {
                            showAttendanceSuccessToast(scan);
                            rememberNotifiedEvent(nextKey);
                        }
                        latestScanEventKey = nextKey;
                        scanNotificationsReady = true;
                    })
                    .catch(() => {});
            };

            pollAttendanceNotification();
            window.setInterval(pollAttendanceNotification, 3000);
        }

        const studentArchiveButton = document.getElementById('archive-button');
        const studentArchiveForm = document.getElementById('archive-form');
        if (studentArchiveButton && studentArchiveForm) {
            const modal = document.createElement('div');
            modal.id = 'archive-student-modal';
            modal.className = 'fixed inset-0 z-50 hidden items-center justify-center bg-slate-950/60 p-5';
            modal.innerHTML =
                `<div class="card w-full max-w-sm p-6 shadow-2xl">
                    <h3 class="text-xl font-black text-slate-900">Archive student profile?</h3>
                    <p class="mt-2 text-sm text-slate-500">The profile, image, and attendance history will be retained. The student will no longer be able to record attendance.</p>
                    <div class="mt-6 flex gap-3">
                        <button type="button" id="cancel-archive-student" class="btn btn-secondary flex-1">Cancel</button>
                        <button type="button" id="confirm-archive-student" class="btn btn-danger flex-1">Archive</button>
                    </div>
                </div>`;
            document.body.appendChild(modal);
            studentArchiveButton.onclick = () => modal.classList.replace('hidden', 'flex');
            document.getElementById('cancel-archive-student').onclick = () => modal.classList.replace('flex', 'hidden');
            document.getElementById('confirm-archive-student').onclick = () => studentArchiveForm.submit();
        }

        const attendanceModeForm = document.getElementById('attendance-mode-form');
        const halfDayModeToggle = document.getElementById('half-day-mode-toggle');
        if (attendanceModeForm && halfDayModeToggle) {
            attendanceModeForm.addEventListener('formdata', event => {
                event.formData.set('attendance_mode', halfDayModeToggle.checked ? 'half' : 'whole');
            });
        }

        document.querySelectorAll('h2').forEach(heading => {
            if (heading.textContent.trim() === 'Teacher sections') heading.textContent = 'Sections';
        });

        const archiveActionClass =
            'mt-5 w-full rounded-xl border border-red-500/40 px-4 py-3 font-bold text-red-400 transition-colors hover:bg-red-600 hover:text-white';
        const studentArchiveAction = document.getElementById('archive-button');
        const teacherArchiveButton = document.getElementById('open-delete-teacher');
        if (studentArchiveAction) studentArchiveAction.className = archiveActionClass;
        if (teacherArchiveButton) teacherArchiveButton.className = archiveActionClass;
    </script>
</body>

</html>
<?php }
