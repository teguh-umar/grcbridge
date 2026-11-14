<?php
// tests/aggregate_sac_test.php — pure SacEolPercent logic, offline.
require __DIR__ . '/bootstrap.php';
require GRCBRIDGE_ROOT . '/src/Aggregate/SacEolPercent.php';

use GlpiPlugin\Grcbridge\Aggregate\SacEolPercent;

$findingItems = [];

// 1. Normal case: 3 of 19 = 15.79%
$findings = [
    ['id' => 1, 'content' => 'EOL finding A', 'assessment_ref' => 'SAC/eol-os', 'status' => 'Open', 'is_deleted' => 0],
    ['id' => 2, 'content' => 'EOL finding B', 'assessment_ref' => 'SAC/eol-os', 'status' => 'Open', 'is_deleted' => 0],
    ['id' => 3, 'content' => 'EOL finding C', 'assessment_ref' => 'SAC/eol-os', 'status' => 'Open', 'is_deleted' => 0],
];
$findingItems = [
    ['plugin_riskregister_findings_id' => 1, 'items_id' => 101, 'itemtype' => 'Computer'],
    ['plugin_riskregister_findings_id' => 1, 'items_id' => 102, 'itemtype' => 'Computer'], // finding 1, host 102
    ['plugin_riskregister_findings_id' => 2, 'items_id' => 102, 'itemtype' => 'Computer'], // finding 2, host 102 (dup host)
    ['plugin_riskregister_findings_id' => 3, 'items_id' => 103, 'itemtype' => 'Computer'],
];
$r = SacEolPercent::calculate($findings, $findingItems, 19);
check('SAC: 3 open findings', $r['open_findings'] === 3);
check('SAC: 3 distinct hosts (101,102,103; 102 counted once)', $r['hosts'] === 3);
check('SAC: total 19', $r['total'] === 19);
check('SAC: value = round(100*3/19,2) = 15.79', $r['value'] === 15.79);

// 2. Cleared marker excluded
$findings2 = [
    ['id' => 1, 'content' => "OS: A\n\n---\nSignal cleared on 2026-11-05: no host left", 'assessment_ref' => 'SAC/eol-os', 'status' => 'Open', 'is_deleted' => 0],
    ['id' => 2, 'content' => 'still open', 'assessment_ref' => 'SAC/eol-os', 'status' => 'Open', 'is_deleted' => 0],
];
$r = SacEolPercent::calculate($findings2, [], 10);
check('SAC: cleared finding excluded', $r['open_findings'] === 1);

// 3. Closed status excluded
$findings3 = [
    ['id' => 1, 'content' => 'open', 'assessment_ref' => 'SAC/eol-os', 'status' => 'Closed', 'is_deleted' => 0],
    ['id' => 2, 'content' => 'open', 'assessment_ref' => 'SAC/eol-os', 'status' => 'Open', 'is_deleted' => 0],
];
$r = SacEolPercent::calculate($findings3, [], 10);
check('SAC: Closed finding excluded', $r['open_findings'] === 1);

// 4. Non-SAC/eol assessment_ref excluded
$findings4 = [
    ['id' => 1, 'content' => 'x', 'assessment_ref' => 'SAC/license-x', 'status' => 'Open', 'is_deleted' => 0],
];
$r = SacEolPercent::calculate($findings4, [], 10);
check('SAC: non-eol ref excluded', $r['open_findings'] === 0);

// 5. Non-Computer itemtype excluded
$findings5 = [
    ['id' => 1, 'content' => 'x', 'assessment_ref' => 'SAC/eol-os', 'status' => 'Open', 'is_deleted' => 0],
];
$fi5 = [
    ['plugin_riskregister_findings_id' => 1, 'items_id' => 101, 'itemtype' => 'Monitor'],
];
$r = SacEolPercent::calculate($findings5, $fi5, 10);
check('SAC: non-Computer itemtype excluded', $r['hosts'] === 0);

// 6. Zero denominator: do not write
$r = SacEolPercent::calculate([], [], 0);
check('SAC: zero total => value null', $r['value'] === null);
check('SAC: zero total => message "no computers"', $r['message'] === 'no computers');

// 7. Rounding boundary: 100*1/3 = 33.33
$r = SacEolPercent::calculate(
    [['id' => 1, 'content' => 'x', 'assessment_ref' => 'SAC/eol', 'status' => 'Open', 'is_deleted' => 0]],
    [['plugin_riskregister_findings_id' => 1, 'items_id' => 1, 'itemtype' => 'Computer']],
    3
);
check('SAC: 1/3 = 33.33', $r['value'] === 33.33);

// 8. 100% case
$r = SacEolPercent::calculate(
    [['id' => 1, 'content' => 'x', 'assessment_ref' => 'SAC/eol', 'status' => 'Open', 'is_deleted' => 0]],
    [['plugin_riskregister_findings_id' => 1, 'items_id' => 1, 'itemtype' => 'Computer']],
    1
);
check('SAC: 1/1 = 100.00', $r['value'] === 100.00);

done();
