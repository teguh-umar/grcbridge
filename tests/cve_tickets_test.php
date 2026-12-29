<?php
// tests/cve_tickets_test.php - cve_tickets (0.1.5), pure part, offline. Synthetic data only.
require __DIR__ . '/bootstrap.php';
require_once GRCBRIDGE_ROOT . '/src/Aggregate/ProductSbomPlan.php';
require_once GRCBRIDGE_ROOT . '/src/Aggregate/CveTicketPlan.php';

use GlpiPlugin\Grcbridge\Aggregate\CveTicketPlan as C;

$alert = static fn (int $n, string $cve, string $sev, string $pkg = 'lodash', string $eco = 'npm', ?float $cvss = null, string $ghsa = 'GHSA-aaaa-bbbb-cccc'): array => [
    'alert_number' => $n, 'ghsa' => $ghsa, 'cve' => $cve, 'severity' => $sev, 'cvss' => $cvss, 'ecosystem' => $eco,
    'package_name' => $pkg, 'manifest_path' => 'package-lock.json', 'vulnerable_range' => '< 4.17.21', 'patched_version' => '4.17.21',
    'summary' => 'Synthetic <b>alert</b>', 'created_at' => '2026-12-01 00:00:00',
];
$vex = static fn (string $vuln, string $status, string $component = '', string $version = ''): array => [
    'vulnerability_id' => $vuln, 'status' => $status, 'component' => $component, 'product_version' => $version,
];

// ---- groups ----
$g = C::groups([
    $alert(1, 'CVE-2026-0001', 'high', 'lodash', 'npm', 7.5),
    $alert(2, 'cve-2026-0001', 'critical', 'lodash', 'npm', 9.1),
    $alert(3, '', 'high', 'django', 'pip', null, 'GHSA-2345-6789-cfgh'),
    $alert(4, '', 'high', 'x', 'npm', null, 'not-a-ghsa'),
]);
check('groups: CVE in any case is one group', isset($g['CVE-2026-0001']) && count($g['CVE-2026-0001']['alerts']) === 2);
check('groups: the most severe severity and highest CVSS win', $g['CVE-2026-0001']['severity'] === 'critical' && $g['CVE-2026-0001']['cvss'] === 9.1);
check('groups: no CVE gives the GHSA id', isset($g['GHSA-2345-6789-cfgh']));
check('groups: no usable id is dropped', count($g) === 2);

// ---- VEX status ----
$st = [$vex('CVE-2026-0001', 'affected'), $vex('CVE-2026-0001', 'not_affected', 'pkg:npm/lodash@4.17.20')];
check('vex: a named component beats the whole product', C::vexStatus($st, 'CVE-2026-0001', 'npm', 'lodash', 'v1.0') === 'not_affected');
check('vex: a component that does not match does not apply', C::vexStatus($st, 'CVE-2026-0001', 'npm', 'underscore', 'v1.0') === 'affected');
check('vex: another vulnerability does not apply', C::vexStatus($st, 'CVE-2026-0002', 'npm', 'lodash', 'v1.0') === '');
check('vex: a statement for another version does not apply', C::vexStatus([$vex('CVE-2026-0001', 'fixed', '', 'v0.9')], 'CVE-2026-0001', 'npm', 'lodash', 'v1.0') === '');
check('vex: a statement for this version applies', C::vexStatus([$vex('CVE-2026-0001', 'fixed', '', 'v1.0')], 'CVE-2026-0001', 'npm', 'lodash', 'v1.0') === 'fixed');
check('vex: the version-specific one beats the all-versions one',
    C::vexStatus([$vex('CVE-2026-0001', 'fixed', '', 'v1.0'), $vex('CVE-2026-0001', 'affected')], 'CVE-2026-0001', 'npm', 'lodash', 'v1.0') === 'fixed');
check('vex: among equals the latest wins',
    C::vexStatus([$vex('CVE-2026-0001', 'not_affected'), $vex('CVE-2026-0001', 'affected')], 'CVE-2026-0001', 'npm', 'lodash', 'v1.0') === 'affected');
check('vex: pypi names compare the PyPI way', C::vexStatus([$vex('CVE-2026-1001', 'not_affected', 'pkg:pypi/zope-interface@6.0')], 'CVE-2026-1001', 'pip', 'zope.interface', '') === 'not_affected');
check('vex: a plain package name matches', C::vexStatus([$vex('CVE-2026-1001', 'not_affected', 'lodash')], 'CVE-2026-1001', 'npm', 'lodash', '') === 'not_affected');
check('vex: the id compares without case', C::vexStatus([$vex('cve-2026-0001', 'fixed')], 'CVE-2026-0001', 'npm', 'lodash', '') === 'fixed');

// ---- left out ----
$grp = C::groups([$alert(1, 'CVE-2026-1001', 'high', 'lodash'), $alert(2, 'CVE-2026-1001', 'high', 'underscore')])['CVE-2026-1001'];
check('left out only when every package is not affected',
    !C::leftOutByVex($grp, [$vex('CVE-2026-1001', 'not_affected', 'pkg:npm/lodash')], '')
    && C::leftOutByVex($grp, [$vex('CVE-2026-1001', 'not_affected', 'pkg:npm/lodash'), $vex('CVE-2026-1001', 'fixed', 'pkg:npm/underscore')], ''));
check('under_investigation and affected do not leave out', !C::leftOutByVex($grp, [$vex('CVE-2026-1001', 'under_investigation')], '')
    && !C::leftOutByVex($grp, [$vex('CVE-2026-1001', 'affected')], ''));
check('a whole-product not_affected leaves out', C::leftOutByVex($grp, [$vex('CVE-2026-1001', 'not_affected')], ''));

// ---- plan: new alerts ----
$alerts = [$alert(1, 'CVE-2026-1001', 'critical'), $alert(2, 'CVE-2026-1002', 'high'), $alert(3, 'CVE-2026-1003', 'moderate'), $alert(4, 'CVE-2026-1004', 'low')];
$p = C::plan($alerts, [11 => [], 12 => []], 'v1.0', [], []);
$do = array_map(static fn (array $a): string => $a['do'] . ':' . $a['vuln'], $p['actions']);
check('plan: critical and high are created, moderate and low are not', $do === ['create:CVE-2026-1001', 'create:CVE-2026-1002']);
check('plan: every Appliance is on the ticket', $p['actions'][0]['appliances'] === [11, 12] && $p['actions'][0]['previous'] === 0 && $p['actions'][0]['row'] === 0);

$p = C::plan($alerts, [11 => [$vex('CVE-2026-1001', 'not_affected')], 12 => []], 'v1.0', [], []);
check('plan: an Appliance VEX leaves out is not on the ticket', $p['actions'][0]['appliances'] === [12]);
$p = C::plan($alerts, [11 => [$vex('CVE-2026-1001', 'not_affected')], 12 => [$vex('CVE-2026-1001', 'fixed')]], 'v1.0', [], []);
check('plan: no Appliance left, no ticket, counted', $p['left_out'] === 1 && $p['actions'][0]['vuln'] === 'CVE-2026-1002');

// ---- plan: tracked rows ----
$rows = [
    'CVE-2026-1001' => ['id' => 1, 'tickets_id' => 101, 'state' => 'open'],
    'CVE-2026-1002' => ['id' => 2, 'tickets_id' => 102, 'state' => 'gone'],
    'CVE-2026-1005' => ['id' => 5, 'tickets_id' => 105, 'state' => 'open'],
    'CVE-2026-1006' => ['id' => 6, 'tickets_id' => 106, 'state' => 'open'],
    'CVE-2026-1007' => ['id' => 7, 'tickets_id' => 107, 'state' => 'gone'],
];
$p = C::plan($alerts, [11 => []], 'v1.0', $rows, [101 => true, 102 => true, 105 => true, 106 => false]);
$by = [];
foreach ($p['actions'] as $a) {
    $by[$a['vuln']] = $a;
}
check('plan: open ticket, still reported: keep', $by['CVE-2026-1001']['do'] === 'keep' && $by['CVE-2026-1001']['tickets_id'] === 101);
check('plan: open ticket, back after gone: back (followup)', $by['CVE-2026-1002']['do'] === 'back');
check('plan: no longer reported, ticket open: gone with a followup', $by['CVE-2026-1005']['do'] === 'gone' && $by['CVE-2026-1005']['followup'] === true);
check('plan: no longer reported, ticket closed: gone without a followup', $by['CVE-2026-1006']['do'] === 'gone' && $by['CVE-2026-1006']['followup'] === false);
check('plan: an already gone row gets nothing more', !isset($by['CVE-2026-1007']));
check('plan: nothing is ever solved', array_diff(array_column($p['actions'], 'do'), ['create', 'keep', 'back', 'gone']) === []);

$p = C::plan([$alert(1, 'CVE-2026-1002', 'high')], [11 => []], 'v1.0', ['CVE-2026-1002' => ['id' => 2, 'tickets_id' => 102, 'state' => 'gone']], [102 => false]);
check('plan: back after its ticket was closed: a new ticket linked to the old one',
    $p['actions'][0]['do'] === 'create' && $p['actions'][0]['previous'] === 102 && $p['actions'][0]['row'] === 2);
$p = C::plan([$alert(1, 'CVE-2026-1002', 'high')], [11 => []], 'v1.0', ['CVE-2026-1002' => ['id' => 2, 'tickets_id' => 102, 'state' => 'gone']], []);
check('plan: a deleted ticket counts as closed', $p['actions'][0]['do'] === 'create' && $p['actions'][0]['previous'] === 102);
$p = C::plan([$alert(1, 'CVE-2026-1001', 'high')], [11 => []], 'v1.0', ['CVE-2026-1001' => ['id' => 1, 'tickets_id' => 101, 'state' => 'open']], [101 => false]);
check('plan: closed while still reported: left alone, counted', $p['actions'] === [] && $p['closed'] === 1);
$p = C::plan([$alert(1, 'CVE-2026-1001', 'moderate')], [11 => []], 'v1.0', ['CVE-2026-1001' => ['id' => 1, 'tickets_id' => 101, 'state' => 'open']], [101 => true]);
check('plan: lowered to moderate is not gone (still reported)', $p['actions'] === []);
$p = C::plan([$alert(1, 'CVE-2026-1001', 'high')], [11 => [$vex('CVE-2026-1001', 'not_affected')]], 'v1.0', ['CVE-2026-1001' => ['id' => 1, 'tickets_id' => 101, 'state' => 'open']], [101 => true]);
check('plan: VEX-left-out while open is not gone', $p['actions'] === [] && $p['left_out'] === 1);
$p = C::plan([], [11 => []], 'v1.0', [], []);
check('plan: no alerts, no rows: nothing', $p['actions'] === [] && $p['left_out'] === 0);

// ---- cap ----
$creates = [];
foreach ([['A', 'high', 7.0, 1], ['B', 'critical', 9.0, 1], ['C', 'critical', 9.8, 2], ['D', 'high', null, 1]] as [$v, $s, $c, $r]) {
    $creates[] = ['do' => 'create', 'vuln' => $v, 'repos_id' => $r, 'group' => ['severity' => $s, 'cvss' => $c]];
}
check('cap: critical first, then the highest CVSS', array_column(C::firstCreates($creates, 3), 'vuln') === ['C', 'B', 'A']);
check('cap: at most the limit', count(C::firstCreates($creates, 2)) === 2 && C::firstCreates($creates, 0) === []);
check('cap: 50 per run by default', C::PER_RUN === 50 && count(C::firstCreates(array_fill(0, 60, $creates[0]))) === 50);

// ---- ticket text ----
$grp = C::groups([$alert(7, 'CVE-2026-0001', 'critical', 'lodash', 'npm', 9.1, 'GHSA-2345-6789-cfgh')])['CVE-2026-0001'];
$t = C::text($grp, ['full_name' => 'example-org/app-one', 'html_url' => 'https://github.com/example-org/app-one'], 'v1.0', ['App <One>']);
check('text: the title names the vulnerability, severity and repository', $t['name'] === 'CVE-2026-0001 (critical) in example-org/app-one');
check('text: values are escaped', str_contains($t['content'], 'App &lt;One&gt;') && str_contains($t['content'], 'Synthetic &lt;b&gt;alert&lt;/b&gt;')
    && !str_contains($t['content'], '<b>alert'));
check('text: links to the alert and the advisory', str_contains($t['content'], 'href="https://github.com/example-org/app-one/security/dependabot/7"')
    && str_contains($t['content'], 'href="https://github.com/advisories/GHSA-2345-6789-cfgh"'));
$t = C::text($grp, ['full_name' => 'x/y', 'html_url' => 'javascript:alert(1)'], '', ['A']);
check('text: an unusable address gives no link', !str_contains($t['content'], 'javascript:') && !str_contains($t['content'], 'dependabot/7'));
check('urgency: critical 5, high 4', C::urgency('critical') === 5 && C::urgency('high') === 4);
check('externalid per repository and vulnerability', C::externalId(3, 'CVE-2026-1001') === 'grcbridge:cve:3:CVE-2026-1001');
check('followups say it is never solved here and are escaped', str_contains(C::goneText('CVE-2026-1001'), 'does not solve it')
    && str_contains(C::backText('<x>'), '&lt;x&gt;'));

done();
