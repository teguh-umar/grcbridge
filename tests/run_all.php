<?php
// tests/run_all.php
$dir = __DIR__;
$failed = 0;
foreach (glob("$dir/*_test.php") as $file) {
    if (basename($file) === 'run_all.php') {
        continue;
    }
    $exit = 0;
    passthru('php ' . escapeshellarg($file), $exit);
    if ($exit !== 0) {
        $failed++;
    }
}
echo $failed === 0 ? "SUITES OK\n" : "SUITES FAILED ($failed files)\n";
exit($failed === 0 ? 0 : 1);
