<?php
require_once __DIR__ . '/../config/db_conn.php';
require_once __DIR__ . '/../includes/jhs-term-schema.php';

ensureJhsTermSchema($conn);
echo "Junior High three-term grading schema is ready. Existing Q1-Q4 records were not changed.\n";
