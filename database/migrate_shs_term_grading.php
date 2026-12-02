<?php
/** Idempotent schema migration for the separate Grade 11–12 trimester record. */
require_once __DIR__ . '/../config/db_conn.php';
require_once __DIR__ . '/../includes/shs-term-schema.php';

if (!in_array('--apply', $argv ?? [], true)) {
    exit("This migration is additive and safe. Re-run with --apply to create the SHS trimester tables.\n");
}
ensureShsTermSchema($conn);
echo "Senior High trimester grading schema is ready.\n";
