<?php
// tests/sophos_kri_test.php — pure core of the three sophosinfo KRIs and their guards, offline.
require __DIR__ . '/bootstrap.php';
require GRCBRIDGE_ROOT . '/src/Guards.php';
require_once GRCBRIDGE_ROOT . '/src/GithubSource.php';
require_once GRCBRIDGE_ROOT . '/src/GrcContract.php';
require_once GRCBRIDGE_ROOT . '/src/SourceContract.php';
require GRCBRIDGE_ROOT . '/src/Aggregate/SophosKri.php';

use GlpiPlugin\Grcbridge\Aggregate\SophosKri;
use GlpiPlugin\Grcbridge\Guards;

$now = strtotime('2026-12-10 12:00:00');
$base = [
    'version' => 1, 'endpoints' => 9, 'linked' => 8, 'computers_without_sophos' => 2,
    'health' => ['good' => 5, 'suspicious' => 1, 'bad' => 1, 'unknown' => 1],
    'stale' => 2, 'stale_days' => 7, 'no_package' => 0, 'tamper_off' => 0,
    'open_alerts' => ['high' => 0, 'medium' => 0, 'low' => 0],
    'synced_at' => '2026-12-10 06:00:00', 'sync_ok' => true,
];

$r = SophosKri::calculate('sophos_uncovered_pct', $base, $now);
check('uncovered: 2 of 10 = 20.00', $r['value'] === 20.0 && str_contains($r['message'], '2 of 10 computers without Sophos'));
check('no excepted key or 0: comment does not mention it', !str_contains($r['message'], 'excepted')
    && !str_contains(SophosKri::calculate('sophos_uncovered_pct', $base + ['computers_excepted' => 0], $now)['message'], 'excepted'));
$x = SophosKri::calculate('sophos_uncovered_pct', $base + ['computers_excepted' => 3], $now);
check('excepted computers are named, value unchanged', $x['value'] === 20.0 && str_contains($x['message'], '3 excepted'));
$r = SophosKri::calculate('sophos_unhealthy_pct', $base, $now);
check('unhealthy: (1+1) of 8 = 25.00, unknown not counted', $r['value'] === 25.0);
$r = SophosKri::calculate('sophos_stale_pct', $base, $now);
check('stale: 2 of 8 = 25.00', $r['value'] === 25.0 && str_contains($r['message'], 'not seen for 7 days'));

$s = array_merge($base, ['linked' => 3, 'computers_without_sophos' => 0, 'stale' => 1]);
check('rounds to 2 decimals (33.33)', SophosKri::calculate('sophos_stale_pct', $s, $now)['value'] === 33.33);
$s = array_merge($base, ['computers_without_sophos' => 0]);
check('nothing uncovered = 0.00, a real value', SophosKri::calculate('sophos_uncovered_pct', $s, $now)['value'] === 0.0);

$s = array_merge($base, ['sync_ok' => false]);
$r = SophosKri::calculate('sophos_uncovered_pct', $s, $now);
check('sync_ok=false: not written, "not current"', $r['value'] === null && str_contains($r['message'], 'not current'));
$s = array_merge($base, ['synced_at' => '2026-12-07 06:00:00']);
check('older than 48 h: not written', SophosKri::calculate('sophos_stale_pct', $s, $now)['value'] === null);
$s = array_merge($base, ['synced_at' => null]);
check('no sync time: not written', SophosKri::calculate('sophos_stale_pct', $s, $now)['value'] === null);
check('empty summary (Api error): not written', SophosKri::calculate('sophos_uncovered_pct', [], $now)['value'] === null);

$s = array_merge($base, ['linked' => 0, 'computers_without_sophos' => 4]);
check('linked=0: unhealthy and stale not written (no divide by zero)',
    SophosKri::calculate('sophos_unhealthy_pct', $s, $now)['value'] === null
    && SophosKri::calculate('sophos_stale_pct', $s, $now)['value'] === null);
check('linked=0: uncovered is 100.00', SophosKri::calculate('sophos_uncovered_pct', $s, $now)['value'] === 100.0);
$s = array_merge($base, ['linked' => 0, 'computers_without_sophos' => 0]);
check('no computers in scope: uncovered not written', SophosKri::calculate('sophos_uncovered_pct', $s, $now)['value'] === null);
$s = array_merge($base, ['stale' => 99]);
check('a count above linked is capped at 100.00', SophosKri::calculate('sophos_stale_pct', $s, $now)['value'] === 100.0);
check('unknown metric: not written', SophosKri::calculate('nope', $base, $now)['value'] === null);

foreach (SophosKri::METRICS as $m) {
    check("GR-3 $m classes fail offline", !Guards::sourceClasses($m)['ok']);
    check("GR-6 $m sophosinfo 0.2.0 tested", Guards::sourceVersions($m, ['sophosinfo' => '0.2.0'])['ok']);
    check("GR-6 $m sophosinfo 0.1.2 (no Api) not tested", !Guards::sourceVersions($m, ['sophosinfo' => '0.1.2'])['ok']);
    check("GR-6 $m unknown version fails", !Guards::sourceVersions($m, [])['ok']);
}

done();
