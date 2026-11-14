<?php
// tools/offline-selfcheck.php
//
// Runs the pure-logic tests offline (no $DB, no GLPI core). Anchored result lines
// ^PASS / ^FAIL. DB-touching code (readers/writer) is NOT covered here — that is
// what the staging run (HANDOFF section 5) verifies. "0 failed" here proves nothing
// about the DB layer.
//
// Run:   php -c C:/glpi-staging/php.ini tools/offline-selfcheck.php
//        (from the plugin folder; openssl, curl, mbstring loaded by that php.ini)

require __DIR__ . '/../tests/bootstrap.php';

$files = [
    __DIR__ . '/../tests/guards_test.php',
    __DIR__ . '/../tests/aggregate_sac_test.php',
    __DIR__ . '/../tests/aggregate_nvd_test.php',
];

$failed = 0;
foreach ($files as $file) {
    $exit = 0;
    passthru('php ' . escapeshellarg($file), $exit);
    if ($exit !== 0) {
        $failed++;
    }
}

echo $failed === 0 ? "OFFLINE SELFCHECK OK\n" : "OFFLINE SELFCHECK FAILED ($failed files)\n";
exit($failed === 0 ? 0 : 1);
