<?php
// tests/backup_coverage_push_test.php — pure builder for backup_coverage_push, offline.
// Fictitious data only (RFC 5737 addresses, example.org hosts).
require __DIR__ . '/bootstrap.php';
require GRCBRIDGE_ROOT . '/src/Aggregate/BackupCoveragePush.php';

use GlpiPlugin\Grcbridge\Aggregate\BackupCoveragePush;

function obj(array $fields): array
{
    return array_merge([
        'name'          => '',
        'ip'            => '',
        'job_name'      => '',
        'last_backup'   => null,
        'abnormal_chain'=> null,
        'source_deleted' => 0,
        'itemtype'      => null,
        'items_id'      => null,
        'match_state'   => null,
    ], $fields);
}

// ---- rows(): source_deleted skipped ----
$rows = BackupCoveragePush::rows([
    obj(['name' => 'host-01.example.org', 'ip' => '192.0.2.1', 'job_name' => 'daily', 'last_backup' => '2026-11-25 02:00:00', 'source_deleted' => 0]),
    obj(['name' => 'host-02.example.org', 'ip' => '192.0.2.2', 'job_name' => 'daily', 'source_deleted' => 1]),
]);
check('rows skips source_deleted', count($rows) === 1);
check('rows host', $rows[0]['host'] === 'host-01.example.org');
check('rows ip', $rows[0]['ip'] === '192.0.2.1');
check('rows job', $rows[0]['job'] === 'daily');
check('rows last_success = last_backup', $rows[0]['last_success'] === '2026-11-25 02:00:00');
check('rows last_attempt = last_backup', $rows[0]['last_attempt'] === '2026-11-25 02:00:00');
check('rows result ok when last_backup set', $rows[0]['result'] === 'ok');

// ---- result mapping ----
$rows = BackupCoveragePush::rows([
    obj(['name' => 'h1', 'last_backup' => null, 'abnormal_chain' => null]),
    obj(['name' => 'h2', 'last_backup' => '2026-11-25 02:00:00', 'abnormal_chain' => null]),
    obj(['name' => 'h3', 'last_backup' => null, 'abnormal_chain' => 1]),
]);
check('result empty when nothing', $rows[0]['result'] === '');
check('result ok when last_backup', $rows[1]['result'] === 'ok');
check('result failed when abnormal_chain', $rows[2]['result'] === 'failed');

// abnormal_chain as backupinfo stores it: tinyint 0/1 (int from the store, string from a raw row).
$rows = BackupCoveragePush::rows([
    obj(['name' => 'h1', 'last_backup' => '2026-11-25 02:00:00', 'abnormal_chain' => 0]),
    obj(['name' => 'h2', 'last_backup' => '2026-11-25 02:00:00', 'abnormal_chain' => '0']),
    obj(['name' => 'h3', 'last_backup' => null, 'abnormal_chain' => 0]),
    obj(['name' => 'h4', 'last_backup' => '2026-11-25 02:00:00', 'abnormal_chain' => 1]),
    obj(['name' => 'h5', 'last_backup' => '2026-11-25 02:00:00', 'abnormal_chain' => '1']),
]);
check('abnormal_chain 0 with a backup = ok', $rows[0]['result'] === 'ok');
check('abnormal_chain "0" with a backup = ok', $rows[1]['result'] === 'ok');
check('abnormal_chain 0 without a backup = empty', $rows[2]['result'] === '');
check('abnormal_chain 1 = failed', $rows[3]['result'] === 'failed');
check('abnormal_chain "1" = failed', $rows[4]['result'] === 'failed');

// ---- empty last_backup ----
$rows = BackupCoveragePush::rows([obj(['name' => 'h1', 'last_backup' => null])]);
check('empty last_backup -> empty strings', $rows[0]['last_success'] === '' && $rows[0]['last_attempt'] === '');

// ---- csv: header line ----
$csv = BackupCoveragePush::csv([]);
check('csv has header', str_starts_with($csv, 'host,ip,job,last_success,last_attempt,result'));

// ---- csv: quoting (comma and quote in name) ----
$rows = BackupCoveragePush::rows([obj(['name' => 'host, "weird".example.org', 'ip' => '192.0.2.1', 'job_name' => 'daily', 'last_backup' => '2026-11-25 02:00:00'])]);
$csv = BackupCoveragePush::csv($rows);
check('csv quotes comma in host', str_contains($csv, '"host, ""weird"".example.org"'));

// ---- csv: LF only ----
check('csv uses LF only', str_contains($csv, "\n") && !str_contains($csv, "\r\n"));

// ---- csv: empty rows still emits header ----
$csv = BackupCoveragePush::csv([]);
check('csv empty is just header + LF', $csv === "host,ip,job,last_success,last_attempt,result\n");

// ---- rowsFromApi(): backupinfo Api::backupObjects() rows (0.6.0) ----
$rows = BackupCoveragePush::rowsFromApi([
    ['name' => 'host-01.example.org', 'ip' => '192.0.2.1', 'job_name' => 'daily', 'computers_id' => 11, 'entities_id' => 0,
        'last_success' => '2026-11-24 02:00:00', 'last_attempt' => '2026-11-25 02:00:00', 'last_result' => 'failed', 'failed' => false],
    ['name' => 'host-02.example.org', 'ip' => '', 'job_name' => 'daily', 'computers_id' => 12, 'entities_id' => 0,
        'last_success' => null, 'last_attempt' => null, 'last_result' => 'unknown', 'failed' => false],
]);
check('api rows: one per row', count($rows) === 2);
check('api rows: columns', array_keys($rows[0]) === BackupCoveragePush::COLUMNS);
check('api rows: own last_attempt, not a copy of last_success',
    $rows[0]['last_success'] === '2026-11-24 02:00:00' && $rows[0]['last_attempt'] === '2026-11-25 02:00:00');
check('api rows: result passed through', $rows[0]['result'] === 'failed' && $rows[1]['result'] === 'unknown');
check('api rows: null dates become empty', $rows[1]['last_success'] === '' && $rows[1]['last_attempt'] === '');

// ---- notCurrent(): freshness the Api reports ----
require GRCBRIDGE_ROOT . '/src/Aggregate/BackupUnprotectedPct.php';
$now = strtotime('2026-12-10 12:00:00');
$fresh = ['sync_ok' => true, 'synced_at' => '2026-12-10 06:00:00'];
check('current data accepted', \GlpiPlugin\Grcbridge\Aggregate\BackupUnprotectedPct::notCurrent($fresh, $now) === '');
foreach ([
    'sync_ok false' => ['sync_ok' => false, 'synced_at' => '2026-12-10 06:00:00'],
    'never synced'  => ['sync_ok' => false, 'synced_at' => null],
    'no sync time'  => ['sync_ok' => true, 'synced_at' => null],
    'older than 48 h' => ['sync_ok' => true, 'synced_at' => '2026-12-08 11:00:00'],
    'empty answer'  => [],
] as $label => $answer) {
    check("not current: $label",
        str_contains(\GlpiPlugin\Grcbridge\Aggregate\BackupUnprotectedPct::notCurrent($answer, $now), 'not current'));
}

done();
