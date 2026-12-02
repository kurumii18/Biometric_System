<?php
require "page-guard.php";
require_once "../includes/csrf-token.php";
require "../config/db_conn.php";
require "../includes/teacher-profile-schema.php";
require "../includes/teacher-assignment-schema.php";
require "../includes/student-placement-options.php";
require "../includes/section-catalog-schema.php";
ensureTeacherProfileColumns($conn);
ensureSectionCatalogColumns($conn);
seedDefaultTeacherSections($conn);
ensureTeacherAssignmentSchema($conn);
require "components.php";
$id = (int) ($_GET["id"] ?? 0);
$stmt = $conn->prepare("SELECT * FROM teachers WHERE TEACHER_ID=?");
$stmt->bind_param("i", $id);
$stmt->execute();
$teacher = $stmt->get_result()->fetch_assoc();
if (!$teacher) {
    http_response_code(404);
    exit("Teacher not found.");
}
adminHead("Teacher profile");
adminSidebar(
    "teachers",
    "Teacher profile",
    "Update account details and grade-section assignments.",
);
?>
<a href="teacher-list.php"
    class="mb-4 inline-flex items-center gap-1.5 text-sm font-bold text-slate-400 transition hover:text-blue-500">
    <?= icon('arrow-left', 'h-4 w-4') ?> Back to Teachers
</a>
<div class="grid gap-7 lg:grid-cols-[minmax(0,1fr)_360px]">
    <section class="card card-body">
        <h2 class="text-2xl font-black text-slate-900"><?= htmlspecialchars(
    $teacher["TEACHER_NAME"],
) ?></h2>
        <form action="update-teacher.php" method="post" class="mt-7 space-y-5"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>"><input type="hidden" name="id" value="<?= $teacher[
    "TEACHER_ID"
] ?>">
            <div class="grid gap-4 sm:grid-cols-2"><label class="block text-sm font-bold text-slate-700">First
                    name<input class="mt-2 w-full rounded-xl border border-slate-300 px-4 py-3" name="first_name" value="<?= htmlspecialchars(
    $teacher["FIRST_NAME"],
) ?>" required></label><label class="block text-sm font-bold text-slate-700">Last name<input
                        class="mt-2 w-full rounded-xl border border-slate-300 px-4 py-3" name="last_name" value="<?= htmlspecialchars(
    $teacher["LAST_NAME"],
) ?>" required></label></div><label class="block text-sm font-bold text-slate-700">Email address<input
                    class="mt-2 w-full rounded-xl border border-slate-300 bg-slate-50 px-4 py-3" value="<?= htmlspecialchars(
    $teacher["TEACHER_USER"],
) ?>" disabled></label>
            <?php if ($teacher['TEACHER_STATUS']==='Active'): ?><div class="rounded-2xl border border-slate-200 p-5"><?php teacherAdvisorySelect($conn, $id); ?></div><?php endif; ?>
            <button class="btn btn-primary w-full">Save
                profile</button>
        </form>
    </section>
    <aside class="space-y-5">
        <form action="update-teacher.php" method="post"
            class="card card-body"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>"><input type="hidden" name="id" value="<?= $teacher[
    "TEACHER_ID"
] ?>"><input type="hidden" name="password_only" value="1">
            <h3 class="text-lg font-black text-slate-900">Change password</h3>
            <div class="mt-4 space-y-4"><label class="block text-sm font-bold text-slate-700">Current password<input
                        class="mt-2 w-full rounded-xl border border-slate-300 px-4 py-3" type="password"
                        name="current_password" required></label><label
                    class="block text-sm font-bold text-slate-700">New password<input
                        class="mt-2 w-full rounded-xl border border-slate-300 px-4 py-3" type="password"
                        name="teacher_pass" minlength="8" required></label><label
                    class="block text-sm font-bold text-slate-700">Confirm new password<input
                        class="mt-2 w-full rounded-xl border border-slate-300 px-4 py-3" type="password"
                        name="teacher_confirm" minlength="8" required></label></div><button
                class="btn btn-primary mt-5 w-full">Update
                password</button>
        </form>
    </aside>
</div>
<script>
    document.addEventListener('DOMContentLoaded', () => {
        const passwordForm = document.querySelector('aside form[action="update-teacher.php"]');
        const passwordLabel = passwordForm?.querySelector('label');
        if (passwordLabel) {
            passwordLabel.firstChild.nodeValue = 'Administrator password';
            passwordForm.querySelector('h3')?.insertAdjacentHTML('afterend',
                '<p class="mt-2 text-sm text-slate-500">Use your current administrator password to change this teacher account password.</p>'
                );
        }
    });
</script>
<?php adminFoot(); ?>
