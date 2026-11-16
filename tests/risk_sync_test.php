<?php
// tests/risk_sync_test.php — pure parts of risk_sync (one-way build + two-way plan), offline.
require __DIR__ . '/bootstrap.php';
require GRCBRIDGE_ROOT . '/src/RiskSync.php';

use GlpiPlugin\Grcbridge\RiskSync;

// grcmanager 2.40.0 default matrix (probability x impact -> level), read from the staging instance.
$grc = [
    'rare'     => ['low' => 'low',    'medium' => 'low',    'high' => 'low',      'critical' => 'medium'],
    'possible' => ['low' => 'low',    'medium' => 'medium', 'high' => 'medium',   'critical' => 'high'],
    'probable' => ['low' => 'low',    'medium' => 'medium', 'high' => 'high',     'critical' => 'critical'],
    'certain'  => ['low' => 'medium', 'medium' => 'high',   'high' => 'critical', 'critical' => 'critical'],
];

// ---- scale map ----
check('MAP covers all 25 cells', count(RiskSync::MAP) === 25);
$mismatch = 0;
for ($l = 1; $l <= 5; $l++) {
    for ($i = 1; $i <= 5; $i++) {
        $cell = RiskSync::cellFor($l, $i);
        if ($cell === null || strtolower(RiskSync::levelName($l * $i)) !== $grc[$cell[0]][$cell[1]]) {
            $mismatch++;
        }
    }
}
check('every cell keeps the Risk Register level in grcmanager', $mismatch === 0);
check('cellFor out of range is null', RiskSync::cellFor(0, 3) === null && RiskSync::cellFor(3, 6) === null);
check('levelName bands', RiskSync::levelName(7) === 'Low' && RiskSync::levelName(8) === 'Medium'
    && RiskSync::levelName(12) === 'High' && RiskSync::levelName(16) === 'Critical');

// ---- build(): one-way fields only ----
$risk = ['id' => 7, 'name' => ' Loss of web tier ', 'inherent_likelihood' => 4, 'inherent_impact' => 5,
    'residual_likelihood' => 0, 'residual_impact' => 0, 'users_id_manager' => 9,
    'risk_event' => 'Server dies', 'risk_cause' => '', 'impact_description' => 'Outage'];
$b = RiskSync::build($risk, 'Core Network', 'http://x/plugins/riskregister/front/risk.form.php?id=7');
check('build gives rating', $b !== null && $b['fields']['probability'] === 'probable' && $b['fields']['impact'] === 'critical');
check('description carries link, real rating, category', str_contains($b['fields']['description'], 'risk.form.php?id=7')
    && str_contains($b['fields']['description'], 'likelihood 4 x impact 5 = 20 (Critical)')
    && str_contains($b['fields']['description'], 'Category: Core Network'));
check('empty cause line is omitted', !str_contains($b['fields']['description'], 'Cause:'));
check('residual blank when not assessed', $b['fields']['residual_probability'] === '' && $b['fields']['residual_impact'] === '');
check('build leaves the two-way fields out of the hash',
    array_intersect(['title', 'users_id', 'treatment', 'status'], array_keys($b['fields'])) === []);
$b2 = RiskSync::build($risk, 'Core Network', 'http://x/plugins/riskregister/front/risk.form.php?id=7');
check('hash is stable', $b['hash'] === $b2['hash']);
$renamed = $risk; $renamed['name'] = 'Another title'; $renamed['status'] = 'Closed';
check('a rename or status change does not change the one-way hash', RiskSync::build($renamed, 'Core Network', 'http://x/plugins/riskregister/front/risk.form.php?id=7')['hash'] === $b['hash']);
$risk['inherent_impact'] = 4;
check('hash changes with the rating', RiskSync::build($risk, 'Core Network', 'u')['hash'] !== $b['hash']);
$r2 = $risk; $r2['residual_likelihood'] = 2; $r2['residual_impact'] = 3;
$b3 = RiskSync::build($r2, '', '');
check('residual mapped when assessed', $b3['fields']['residual_probability'] === 'rare' && $b3['fields']['residual_impact'] === 'medium');
check('no link line without url', !str_contains($b3['fields']['description'], 'Source:'));
check('unscored risk is null', RiskSync::build(['id' => 1, 'name' => 'x', 'inherent_likelihood' => 0, 'inherent_impact' => 0], '', '') === null);
check('deleted at source', RiskSync::isDeletedAtSource(['is_deleted' => 1]) && !RiskSync::isDeletedAtSource(['is_deleted' => 0]));

// ---- canonical forms ----
$cr = RiskSync::canonR(['name' => ' T ', 'treatment_option' => 'Mitigate', 'status' => 'In Treatment', 'users_id_manager' => 4]);
check('canonR', $cr === ['title' => 'T', 'treatment' => 'mitigate', 'status' => 'in_treatment', 'owner' => 4]);
check('canonR: Treated has no counterpart', RiskSync::canonR(['status' => 'Treated'])['status'] === null);
check('canonR: empty treatment is empty string', RiskSync::canonR(['treatment_option' => null])['treatment'] === '');
$cg = RiskSync::canonG(['title' => '[RR-7] T', 'treatment' => 'mitigate', 'status' => 'identified', 'users_id' => 4], 7);
check('canonG strips the [RR-id] prefix and maps status', $cg === ['title' => 'T', 'treatment' => 'mitigate', 'status' => 'open', 'owner' => 4]);
check('canonG: a title without the prefix is kept', RiskSync::canonG(['title' => 'Typed by admin'], 7)['title'] === 'Typed by admin');
check('canonG: accepted has no counterpart', RiskSync::canonG(['status' => 'accepted'], 7)['status'] === null);
check('nativeR maps back', RiskSync::nativeR(['title' => 'T', 'treatment' => 'transfer', 'status' => 'closed', 'owner' => 3])
    === ['name' => 'T', 'treatment_option' => 'Transfer', 'status' => 'Closed', 'users_id_manager' => 3]);
check('nativeG maps back', RiskSync::nativeG(['title' => 'T', 'treatment' => '', 'status' => 'open', 'owner' => 0], 7)
    === ['title' => '[RR-7] T', 'treatment' => '', 'status' => 'identified', 'users_id' => 0]);

// ---- plan(): three-way compare ----
$base = ['title' => 'T', 'treatment' => '', 'status' => 'open', 'owner' => 0];
$same = $base;
$p = RiskSync::plan($base, $same, $same, '2026-01-01 10:00:00', '2026-01-01 10:00:00');
check('plan: nothing changed, nothing to do', $p['toR'] === [] && $p['toG'] === [] && $p['conflicts'] === []);

$p = RiskSync::plan($base, ['title' => 'New'] + $base, $base, '2026-01-02 00:00:00', '2026-01-01 00:00:00');
check('plan: only riskregister changed -> to grcmanager', $p['toG'] === ['title' => 'New'] && $p['toR'] === []);

$p = RiskSync::plan($base, $base, ['treatment' => 'accept'] + $base, '2026-01-01 00:00:00', '2026-01-02 00:00:00');
check('plan: only grcmanager changed -> to riskregister', $p['toR'] === ['treatment' => 'accept'] && $p['toG'] === []);

$p = RiskSync::plan($base, ['title' => 'R'] + $base, ['status' => 'closed'] + $base, '2026-01-02 00:00:00', '2026-01-03 00:00:00');
check('plan: different fields on each side both flow', $p['toG'] === ['title' => 'R'] && $p['toR'] === ['status' => 'closed'] && $p['conflicts'] === []);

$p = RiskSync::plan($base, ['title' => 'R'] + $base, ['title' => 'G'] + $base, '2026-01-02 00:00:00', '2026-01-03 00:00:00');
check('plan: same field changed on both, grcmanager edited later -> grcmanager wins',
    $p['toR'] === ['title' => 'G'] && $p['toG'] === [] && $p['conflicts'] === ['title']);

$p = RiskSync::plan($base, ['title' => 'R'] + $base, ['title' => 'G'] + $base, '2026-01-03 00:00:00', '2026-01-02 00:00:00');
check('plan: riskregister edited later -> riskregister wins', $p['toG'] === ['title' => 'R'] && $p['toR'] === []);

$p = RiskSync::plan($base, ['title' => 'R'] + $base, ['title' => 'G'] + $base, '2026-01-02 00:00:00', '2026-01-02 00:00:00');
check('plan: a tie goes to riskregister', $p['toG'] === ['title' => 'R'] && $p['toR'] === []);

$p = RiskSync::plan([], ['title' => 'R'] + $base, ['title' => 'G'] + $base, '2026-01-01 00:00:00', '2026-01-05 00:00:00');
check('plan: no base and they differ -> later edit wins', $p['toR'] === ['title' => 'G'] && $p['conflicts'] === ['title']);

$p = RiskSync::plan($base, ['status' => null] + $base, ['status' => 'closed'] + $base, '2026-01-01 00:00:00', '2026-01-02 00:00:00');
check('plan: a value one side cannot express is left alone', !isset($p['toR']['status']) && !isset($p['toG']['status']));

$p = RiskSync::plan($base, $base, $base, '', '');
check('plan: settled fields are kept in the new base', $p['base'] === $base);

// loop safety: after the plan is applied and the base updated, the next plan is empty
$r = ['title' => 'New'] + $base;
$p1 = RiskSync::plan($base, $r, $base, '2026-01-02 00:00:00', '2026-01-01 00:00:00');
$g2 = $p1['toG'] + $base;
$p2 = RiskSync::plan($p1['base'] + $p1['toG'], $r, $g2, '2026-01-02 00:00:00', '2026-01-02 00:00:01');
check('plan: applying a change does not bounce back', $p2['toR'] === [] && $p2['toG'] === [] && $p2['conflicts'] === []);

// ---- grcmanager 2.53+: the entity follows the source risk, only when the column exists ----
$url7 = 'http://x/plugins/riskregister/front/risk.form.php?id=7';
$withE = RiskSync::build($risk + ['entities_id' => 2, 'is_recursive' => 1], 'Core Network', $url7, true);
check('entity: carried when grcmanager has the column', $withE['fields']['entities_id'] === 2 && $withE['fields']['is_recursive'] === 1);
$noE = RiskSync::build($risk + ['entities_id' => 2, 'is_recursive' => 1], 'Core Network', $url7, false);
check('entity: absent before 2.53 (no column)', !array_key_exists('entities_id', $noE['fields']) && !array_key_exists('is_recursive', $noE['fields']));
check('entity: moving the source risk changes the hash', RiskSync::build($risk + ['entities_id' => 1], 'Core Network', $url7, true)['hash'] !== $withE['hash']);
check('entity: default is the root entity, not recursive', RiskSync::build($risk, 'Core Network', $url7, true)['fields']['entities_id'] === 0
    && RiskSync::build($risk, 'Core Network', $url7, true)['fields']['is_recursive'] === 0);

done();
