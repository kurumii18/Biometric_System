<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This maintenance script can run only from the server command line.');
}

require __DIR__ . '/../config/db_conn.php';
require __DIR__ . '/../includes/automatic-absence.php';

$result = finalizeAutomaticAbsences($conn);
echo 'Automatic absence run: ' . $result['created'] . ' learner(s) marked absent for ' . $result['date'] . ' (' . $result['reason'] . ').' . PHP_EOL;
