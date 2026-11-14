<?php
// tests/aggregate_nvd_test.php — pure NvdCriticalOs pair counting, offline.
require __DIR__ . '/bootstrap.php';
require GRCBRIDGE_ROOT . '/src/Aggregate/NvdCriticalOs.php';

use GlpiPlugin\Grcbridge\Aggregate\NvdCriticalOs;

// 1. Distinct (computer, CVE) pairs; duplicate computer+CVE counted once.
$pairs = [
    ['items_id' => 101, 'vuln_id' => 500],
    ['items_id' => 101, 'vuln_id' => 500], // duplicate pair
    ['items_id' => 101, 'vuln_id' => 501], // same computer, different CVE
    ['items_id' => 102, 'vuln_id' => 500], // different computer, same CVE
];
$r = NvdCriticalOs::calculate($pairs);
check('NVD: 4 input rows', count($pairs) === 4);
check('NVD: 3 distinct pairs', $r['pairs'] === 3);
check('NVD: 2 distinct CVEs', $r['distinct'] === 2);
check('NVD: value = pairs = 3', $r['value'] === 3);

// 2. Empty input
$r = NvdCriticalOs::calculate([]);
check('NVD: empty => value 0', $r['value'] === 0);
check('NVD: empty => pairs 0', $r['pairs'] === 0);
check('NVD: empty => distinct 0', $r['distinct'] === 0);

// 3. Single pair
$r = NvdCriticalOs::calculate([['items_id' => 7, 'vuln_id' => 9]]);
check('NVD: single => value 1', $r['value'] === 1);

// 4. Same CVE on many computers = many pairs, one distinct CVE
$many = [];
for ($i = 1; $i <= 10; $i++) {
    $many[] = ['items_id' => $i, 'vuln_id' => 42];
}
$r = NvdCriticalOs::calculate($many);
check('NVD: 10 computers, 1 CVE => 10 pairs, 1 distinct', $r['pairs'] === 10 && $r['distinct'] === 1);

done();
