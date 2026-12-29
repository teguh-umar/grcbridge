<?php
// tests/sophos_tickets_test.php — pure core of sophos_open_tickets and its guards, offline.
require __DIR__ . '/bootstrap.php';
require GRCBRIDGE_ROOT . '/src/Guards.php';
require_once GRCBRIDGE_ROOT . '/src/GithubSource.php';
require_once GRCBRIDGE_ROOT . '/src/GrcContract.php';
require_once GRCBRIDGE_ROOT . '/src/SourceContract.php';
require GRCBRIDGE_ROOT . '/src/Aggregate/SophosKri.php';
require GRCBRIDGE_ROOT . '/src/Aggregate/SophosOpenTickets.php';

use GlpiPlugin\Grcbridge\Aggregate\SophosOpenTickets as T;
use GlpiPlugin\Grcbridge\Guards;

$now = strtotime('2026-12-10 12:00:00');
$ok = ['synced_at' => '2026-12-10 06:00:00', 'sync_ok' => true, 'revision' => 2];
$tk = static fn (int $id, string $f): array => ['tickets_id' => $id, 'finding' => $f, 'opened_at' => '2026-12-09 08:00:00', 'status' => 2];
$zero = ['health_bad' => 0, 'tamper_off' => 0, 'alert_high' => 0, 'stale' => 0, 'no_package' => 0];

$s = $ok + ['open' => array_merge($zero, ['health_bad' => 2, 'stale' => 3]), 'total_open' => 5, 'tickets' => [
    $tk(1207, 'health_bad'), $tk(1204, 'stale'), $tk(1201, 'health_bad'), $tk(1195, 'stale'), $tk(1190, 'stale'),
]];
$r = T::calculate($s, $now);
check('value = total open (5)', $r['value'] === 5.0);
check('comment lists numbers per finding, newest first',
    $r['message'] === 'open Sophos tickets 5 (health_bad 2: #1207 #1201; stale 3: #1204 #1195 #1190)');
check('comment has no hostnames, only # numbers', preg_match('/^[a-z0-9 :;#()_]+$/i', $r['message']) === 1);

$r = T::calculate($ok + ['open' => $zero, 'tickets' => []], $now);
check('nothing open = 0.00, a real value', $r['value'] === 0.0 && $r['message'] === 'no open Sophos tickets');

// More than 10 ids for one finding: first 10 shown, "+N more".
$many = [];
for ($i = 0; $i < 14; $i++) {
    $many[] = $tk(2000 - $i, 'stale');
}
$r = T::calculate($ok + ['open' => array_merge($zero, ['stale' => 14]), 'tickets' => $many], $now);
check('10 ids per finding then +4 more', str_contains($r['message'], '+4 more') && substr_count($r['message'], '#') === 10);

// Hard length cap: all five findings with many ids stays within the byte cap, counts kept.
$all = []; $open = $zero;
foreach (T::FINDINGS as $fi => $f) {
    for ($i = 0; $i < 30; $i++) {
        $all[] = $tk(100000 + $fi * 1000 + $i, $f);
    }
    $open[$f] = 30;
}
$r = T::calculate($ok + ['open' => $open, 'tickets' => $all], $now);
check('comment never longer than the cap', strlen($r['message']) <= T::MAX_COMMENT_BYTES);
check('value still the full total (150)', $r['value'] === 150.0);
check('shortened comment keeps every finding count', str_contains($r['message'], 'health_bad 30') && str_contains($r['message'], 'no_package 30'));

check('count above the listed ids shows +N more', str_contains(
    T::comment($ok + ['open' => array_merge($zero, ['stale' => 3]), 'tickets' => [$tk(5, 'stale')]]), 'stale 3: #5 +2 more'));
check('unknown finding and bad ids are ignored', T::comment($ok + ['open' => array_merge($zero, ['stale' => 1]),
    'tickets' => [$tk(0, 'stale'), $tk(9, 'weird')]]) === 'open Sophos tickets 1 (stale 1)');

// Not current / too old.
check('sync_ok=false: not written', T::calculate(array_merge($s, ['sync_ok' => false]), $now)['value'] === null);
check('older than 48 h: not written', T::calculate(array_merge($s, ['synced_at' => '2026-12-07 06:00:00']), $now)['value'] === null);
check('revision 1 (no ticket data): not written', T::calculate(array_merge($s, ['revision' => 1]), $now)['value'] === null);
check('empty Api answer: not written', T::calculate([], $now)['value'] === null);

// Guards.
check('GR-3 sophos_open_tickets classes fail offline', !Guards::sourceClasses('sophos_open_tickets')['ok']);
check('GR-6 sophosinfo 0.3.0 tested for tickets', Guards::sourceVersions('sophos_open_tickets', ['sophosinfo' => '0.3.0'])['ok']);
check('GR-6 sophosinfo 0.2.0 has no ticket Api: not tested for tickets',
    !Guards::sourceVersions('sophos_open_tickets', ['sophosinfo' => '0.2.0'])['ok']);
check('GR-6 unknown version fails', !Guards::sourceVersions('sophos_open_tickets', [])['ok']);
check('GR-2 grcmanager 2.99.0.1266 (production VM build) is tested', Guards::grcmanagerVersion('2.99.0.1266')['ok']);
check('GR-2 grcmanager 2.99.0 (git version) is not tested', !Guards::grcmanagerVersion('2.99.0')['ok']);
check('GR-2 grcmanager 2.107.0 is tested', Guards::grcmanagerVersion('2.107.0')['ok']);
foreach (['0.3.0-rc1', '0.3.0-rc2', '0.3.0'] as $v) {
    foreach (['sophos_uncovered_pct', 'sophos_unhealthy_pct', 'sophos_stale_pct'] as $src) {
        check("GR-6 $src accepts sophosinfo $v", Guards::sourceVersions($src, ['sophosinfo' => $v])['ok']);
    }
}
check('GR-6 sophosinfo 0.2.0-rc2 tested for the coverage KRIs', Guards::sourceVersions('sophos_stale_pct', ['sophosinfo' => '0.2.0-rc2'])['ok']);

// ---- the daily task runs every source except the session-bound push ----
require GRCBRIDGE_ROOT . '/src/Cron.php';
$daily = \GlpiPlugin\Grcbridge\Cron::DAILY_SOURCES;
foreach (['sophos_uncovered_pct', 'sophos_unhealthy_pct', 'sophos_stale_pct', 'sophos_open_tickets', 'backup_unprotected_pct', 'risk_sync'] as $source) {
    check("daily task runs $source", in_array($source, $daily, true));
}
check('daily task leaves out backup_coverage_push', !in_array('backup_coverage_push', $daily, true));
check('0.3.1-rc1 accepted for coverage and tickets',
    \GlpiPlugin\Grcbridge\Guards::sourceVersions('sophos_stale_pct', ['sophosinfo' => '0.3.1-rc1'])['ok']
    && \GlpiPlugin\Grcbridge\Guards::sourceVersions('sophos_open_tickets', ['sophosinfo' => '0.3.1-rc1'])['ok']);

done();
