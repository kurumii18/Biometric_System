<?php
require "page-guard.php";
require_once "../includes/csrf-token.php";
if ($_SESSION["user-role"] !== "administrator") {
    http_response_code(403);
    exit("Administrators only.");
}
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
$placement = teacherSectionPlacementOptions($conn);
adminHead("Add teacher");
adminSidebar(
    "teachers",
    "Add teacher",
    "Create a teacher account. Grade and section access can be added later or assigned from a School Form import.",
);
?>
<div class="mx-auto max-w-3xl">
    <a href="teacher-list.php"
        class="mb-4 inline-flex items-center gap-1.5 text-sm font-bold text-slate-400 transition hover:text-blue-500">
        <?= icon('arrow-left', 'h-4 w-4') ?> Back to Teachers
    </a>
</div>
<section class="card card-body mx-auto max-w-3xl">
    <p class="text-sm font-bold uppercase tracking-widest text-blue-600">People & permissions</p>
    <h2 class="mt-2 text-2xl font-black text-slate-900">Create teacher account</h2>
    <p class="mt-2 text-slate-500">Create the account first. Grade and section access is optional and can be added later
        or assigned automatically from a School Form import.</p>
    <form action="save-teacher.php" method="post" class="mt-7 space-y-5"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
        <div class="grid gap-4 sm:grid-cols-2"><label class="block text-sm font-bold text-slate-700">First name<input
                    class="mt-2 w-full rounded-xl border border-slate-300 px-4 py-3" name="first_name" maxlength="80"
                    autocomplete="given-name" required></label><label
                class="block text-sm font-bold text-slate-700">Last name<input
                    class="mt-2 w-full rounded-xl border border-slate-300 px-4 py-3" name="last_name" maxlength="80"
                    autocomplete="family-name" required></label></div><label
            class="block text-sm font-bold text-slate-700">Email address<input
                class="mt-2 w-full rounded-xl border border-slate-300 px-4 py-3" type="email" name="teacher_user"
                maxlength="100" required></label>
        <div class="rounded-xl border border-slate-200 p-4">
            <p class="text-sm font-bold text-slate-700">Password</p>
            <div class="mt-3 grid gap-4 sm:grid-cols-2"><label
                    class="block text-sm font-semibold text-slate-600">Password<input id="teacher-pass"
                        class="mt-2 w-full rounded-xl border border-slate-300 px-4 py-3" type="password"
                        name="teacher_pass" minlength="8" required></label><label
                    class="block text-sm font-semibold text-slate-600">Confirm password<input id="teacher-confirm"
                        class="mt-2 w-full rounded-xl border border-slate-300 px-4 py-3" type="password"
                        name="teacher_confirm" minlength="8" required></label></div>
        </div>
        <div class="rounded-2xl border border-slate-200 p-5"><?php teacherAdvisorySelect($conn, 0); ?></div>
        <button class="btn btn-primary w-full">Create
            teacher account</button>
    </form>
</section>
<script>
    document.querySelector('form').onsubmit = e => {
        if (document.getElementById('teacher-pass').value !== document.getElementById('teacher-confirm').value) {
            e.preventDefault();
            alert('Passwords do not match.')
        }
    };
</script>
<?php adminFoot(); ?>
