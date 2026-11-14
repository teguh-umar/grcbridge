<?php
// tests/risk_sync_test.php — pure parts of risk_sync, offline.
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

$risk = ['id' => 7, 'name' => ' Loss of web tier ', 'inherent_likelihood' => 4, 'inherent_impact' => 5,
    'residual_likelihood' => 0, 'residual_impact' => 0, 'users_id_manager' => 9,
    'risk_event' => 'Server dies', 'risk_cause' => '', 'impact_description' => 'Outage'];
$b = RiskSync::build($risk, 'Core Network', 'http://x/plugins/riskregister/front/risk.form.php?id=7');
check('build gives owned fields', $b !== null && $b['fields']['title'] === '[RR-7] Loss of web tier'
    && $b['fields']['probability'] === 'probable' && $b['fields']['impact'] === 'critical');
check('description carries link, real rating, category', str_contains($b['fields']['description'], 'risk.form.php?id=7')
    && str_contains($b['fields']['description'], 'likelihood 4 x impact 5 = 20 (Critical)')
    && str_contains($b['fields']['description'], 'Category: Core Network'));
check('empty cause line is omitted', !str_contains($b['fields']['description'], 'Cause:'));
check('residual blank when not assessed', $b['fields']['residual_probability'] === '' && $b['fields']['residual_impact'] === '');
check('owner passed when set', $b['fields']['users_id'] === 9);
$forbidden = ['treatment', 'status', 'review_date', 'justification', 'users_id_acceptance'];
check('never sends grcmanager-owned fields', array_intersect($forbidden, array_keys($b['fields'])) === []);

$b2 = RiskSync::build($risk, 'Core Network', 'http://x/plugins/riskregister/front/risk.form.php?id=7');
check('hash is stable', $b['hash'] === $b2['hash']);
$risk['inherent_impact'] = 4;
check('hash changes with the source', RiskSync::build($risk, 'Core Network', 'u')['hash'] !== $b['hash']);

$r2 = $risk + [];
$r2['residual_likelihood'] = 2; $r2['residual_impact'] = 3;
$b3 = RiskSync::build($r2, '', '');
check('residual mapped when assessed', $b3['fields']['residual_probability'] === 'rare' && $b3['fields']['residual_impact'] === 'medium');
check('no link line without url', !str_contains($b3['fields']['description'], 'Source:'));
$r2['users_id_manager'] = 0;
check('owner omitted when 0', !array_key_exists('users_id', RiskSync::build($r2, '', '')['fields']));

check('unscored risk is null', RiskSync::build(['id' => 1, 'name' => 'x', 'inherent_likelihood' => 0, 'inherent_impact' => 0], '', '') === null);
check('closed status closes at source', RiskSync::isClosedAtSource(['status' => 'Closed', 'is_deleted' => 0]));
check('deleted closes at source', RiskSync::isClosedAtSource(['status' => 'Open', 'is_deleted' => 1]));
check('open stays open', !RiskSync::isClosedAtSource(['status' => 'In Treatment', 'is_deleted' => 0]));

done();
