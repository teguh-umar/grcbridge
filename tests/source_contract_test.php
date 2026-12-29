<?php
// tests/source_contract_test.php — 0.1.3: riskregister and sac accepted by contract instead of by version list. Offline.
require __DIR__ . '/bootstrap.php';
require GRCBRIDGE_ROOT . '/src/Guards.php';
require_once GRCBRIDGE_ROOT . '/src/GithubSource.php';
require_once GRCBRIDGE_ROOT . '/src/GrcContract.php';
require_once GRCBRIDGE_ROOT . '/src/SourceContract.php';
require __DIR__ . '/source_contract_fakes.php';

use GlpiPlugin\Grcbridge\Guards;
use GlpiPlugin\Grcbridge\SourceContract as SC;

$all = static fn (string $t, string $c): bool => true;
$rr  = '\\FakeSrc\\RrGood\\';
$sac = '\\FakeSrc\\SacGood\\';

// ---- version rule ----
check('MIN riskregister 2.3.3, sac 1.8.1', SC::MIN === ['riskregister' => '2.3.3', 'sac' => '1.8.1']);
check('riskregister 2.3.4 and 2.4.0 and 3.0.0 go by contract',
    SC::byContract('riskregister', '2.3.4', Guards::TESTED_RISKREGISTER)
    && SC::byContract('riskregister', '2.4.0', Guards::TESTED_RISKREGISTER)
    && SC::byContract('riskregister', '3.0.0', Guards::TESTED_RISKREGISTER));
check('riskregister 2.3.3 is tested, not by contract', !SC::byContract('riskregister', '2.3.3', Guards::TESTED_RISKREGISTER));
check('riskregister 2.3.0 is older than the minimum', !SC::byContract('riskregister', '2.3.0', Guards::TESTED_RISKREGISTER));
check('sac 1.8.2 and 1.9.0 go by contract, 1.8.0 and 1.8.1 do not',
    SC::byContract('sac', '1.8.2', Guards::TESTED_SAC) && SC::byContract('sac', '1.9.0', Guards::TESTED_SAC)
    && !SC::byContract('sac', '1.8.0', Guards::TESTED_SAC) && !SC::byContract('sac', '1.8.1', Guards::TESTED_SAC));
check('a pre-release, an empty or odd version never goes by contract',
    !SC::byContract('sac', '1.9.0-rc1', Guards::TESTED_SAC) && !SC::byContract('sac', '', Guards::TESTED_SAC)
    && !SC::byContract('sac', 'dev', Guards::TESTED_SAC));
check('a plugin without a contract never goes by contract', !SC::byContract('nvd', '9.9.9', Guards::TESTED_NVD));

// ---- what each source uses ----
check('sac_eol_pct reads riskregister findings and their items',
    array_keys(SC::columns('riskregister', 'sac_eol_pct')) === ['glpi_plugin_riskregister_findings', 'glpi_plugin_riskregister_findings_items']);
check('risk_sync reads riskregister risks and categories',
    array_keys(SC::columns('riskregister', 'risk_sync')) === ['glpi_plugin_riskregister_risks', 'glpi_plugin_riskregister_riskcategories']);
check('risk_sync needs the residual and entity columns',
    in_array('residual_impact', SC::columns('riskregister', 'risk_sync')['glpi_plugin_riskregister_risks'], true)
    && in_array('is_recursive', SC::columns('riskregister', 'risk_sync')['glpi_plugin_riskregister_risks'], true));
check('ALL is the union of both sources', count(SC::columns('riskregister', SC::ALL)) === 4);
check('sac has no table of its own', SC::columns('sac', SC::ALL) === []);
check('risk_sync does not concern sac', SC::methods('sac', 'risk_sync') === [] && SC::constants('sac', 'risk_sync') === []);

// ---- the contract holds on the expected shape ----
foreach (['sac_eol_pct', 'risk_sync', SC::ALL] as $s) {
    $g = SC::check('riskregister', $s, $all, $rr);
    check("riskregister contract holds: $s", $g['ok'] && $g['reason'] === '');
}
$g = SC::check('sac', 'sac_eol_pct', $all, $sac);
check('sac contract holds (private CLEARED_MARKER read through Reflection)', $g['ok']);

// ---- each kind of change is refused, with a reason ----
$g = SC::check('riskregister', 'sac_eol_pct', $all, '\\FakeSrc\\RrNoFinding\\');
check('missing Finding class refused', !$g['ok'] && str_contains($g['reason'], 'class Finding missing'));
check('risk_sync does not need Finding', SC::check('riskregister', 'risk_sync', $all, '\\FakeSrc\\RrNoFinding\\')['ok']);
$g = SC::check('riskregister', 'risk_sync', $all, '\\FakeSrc\\RrStatusGone\\');
check('a risk status that is gone is refused', !$g['ok'] && str_contains($g['reason'], 'Risk::STATUSES no longer has "In Treatment"'));
$g = SC::check('riskregister', 'risk_sync', $all, '\\FakeSrc\\RrTreatmentRenamed\\');
check('a renamed treatment is refused', !$g['ok'] && str_contains($g['reason'], 'no longer has "Mitigate"'));
$g = SC::check('riskregister', 'sac_eol_pct', $all, '\\FakeSrc\\RrFindingStatusNotList\\');
check('Finding::STATUSES that is not a list is refused', !$g['ok'] && str_contains($g['reason'], 'is not a list'));
$g = SC::check('riskregister', 'risk_sync', $all, '\\FakeSrc\\RrUpdateStatic\\');
check('Risk::update() turned static is refused', !$g['ok'] && str_contains($g['reason'], 'Risk::update() is static'));
$g = SC::check('riskregister', 'risk_sync', $all, '\\FakeSrc\\RrGetFromDbPrivate\\');
check('Risk::getFromDB() no longer public is refused', !$g['ok'] && str_contains($g['reason'], 'is not public'));
$g = SC::check('sac', 'sac_eol_pct', $all, '\\FakeSrc\\SacMarkerChanged\\');
check('a changed cleared marker is refused', !$g['ok'] && str_contains($g['reason'], 'Summary::CLEARED_MARKER changed'));
$g = SC::check('sac', 'sac_eol_pct', $all, '\\FakeSrc\\SacNoMarker\\');
check('a missing cleared marker is refused', !$g['ok'] && str_contains($g['reason'], 'CLEARED_MARKER missing'));
$g = SC::check('sac', 'sac_eol_pct', $all, '\\FakeSrc\\SacNoEolScan\\');
check('a missing EOL scan class is refused', !$g['ok'] && str_contains($g['reason'], 'class Eol\\EolScan missing'));

$noRef = static fn (string $t, string $c): bool => !($t === 'glpi_plugin_riskregister_findings' && $c === 'assessment_ref');
$g = SC::check('riskregister', 'sac_eol_pct', $noRef, $rr);
check('a missing findings.assessment_ref is refused', !$g['ok'] && str_contains($g['reason'], 'column glpi_plugin_riskregister_findings.assessment_ref missing'));
check('that column does not concern risk_sync', SC::check('riskregister', 'risk_sync', $noRef, $rr)['ok']);
$noCat = static fn (string $t, string $c): bool => $t !== 'glpi_plugin_riskregister_riskcategories';
check('a missing riskcategories table is refused for risk_sync', !SC::check('riskregister', 'risk_sync', $noCat, $rr)['ok']);
$throws = static function (string $t, string $c): bool { throw new \RuntimeException('db down'); };
$g = SC::check('riskregister', 'risk_sync', $throws, $rr);
check('a column check that throws is refused, not fatal', !$g['ok'] && str_contains($g['reason'], 'check failed: RuntimeException'));
check('every reason names the plugin', str_starts_with(SC::check('sac', 'sac_eol_pct', $all, '\\FakeSrc\\SacNoMarker\\')['reason'], 'sac contract: ')
    && str_starts_with(SC::check('riskregister', 'risk_sync', $throws, $rr)['reason'], 'riskregister contract: '));
check('an unknown plugin has no contract', !SC::check('nvd', 'nvd_critical_os', $all)['ok']);

// ---- GR-6b in the guard table (real namespaces: the classes do not exist offline) ----
$g = Guards::sourceContracts('risk_sync', ['riskregister' => '2.3.4'], $all);
check('GR-6b checks an untested riskregister (offline: its classes are missing)', !$g['ok'] && str_starts_with($g['reason'], 'riskregister contract: class Risk missing'));
check('GR-6b skips a tested riskregister', Guards::sourceContracts('risk_sync', ['riskregister' => '2.3.3'], $all)['ok']);
$g = Guards::sourceContracts('sac_eol_pct', ['sac' => '1.8.1', 'riskregister' => '2.3.3'], $all);
check('GR-6b skips tested sac and riskregister for sac_eol_pct', $g['ok']);
$g = Guards::sourceContracts('sac_eol_pct', ['sac' => '1.9.0', 'riskregister' => '2.3.3'], $all);
check('GR-6b checks an untested sac for sac_eol_pct', !$g['ok'] && str_starts_with($g['reason'], 'sac contract: '));
check('GR-6b does not concern other sources', Guards::sourceContracts('nvd_critical_os', ['riskregister' => '9.9.9', 'sac' => '9.9.9'])['ok']);
check('testedFor() gives the lists', Guards::testedFor('sac') === Guards::TESTED_SAC && Guards::testedFor('riskregister') === Guards::TESTED_RISKREGISTER
    && Guards::testedFor('nvd') === []);

// ---- the staging test hook (last: a constant cannot be undefined) ----
define('PLUGIN_GRCBRIDGE_SOURCE_CONTRACT_FAIL', 'sac');
$g = SC::check('sac', 'sac_eol_pct', $all, $sac);
check('the test hook refuses the named plugin', !$g['ok'] && $g['reason'] === 'sac contract: test hook');
check('the test hook leaves the other plugin alone', SC::check('riskregister', 'risk_sync', $all, $rr)['ok']);

done();
