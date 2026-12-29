<?php
// tests/grc_contract_test.php — 0.1.2: grcmanager accepted by contract instead of by version list. Offline.
require __DIR__ . '/bootstrap.php';
require GRCBRIDGE_ROOT . '/src/Guards.php';
require_once GRCBRIDGE_ROOT . '/src/GithubSource.php';
require_once GRCBRIDGE_ROOT . '/src/GrcContract.php';
require_once GRCBRIDGE_ROOT . '/src/SourceContract.php';
require __DIR__ . '/grc_contract_fakes.php';

use GlpiPlugin\Grcbridge\GrcContract;
use GlpiPlugin\Grcbridge\Guards;

$good = '\\FakeGrc\\Good\\';
$bad  = '\\FakeGrc\\Bad\\';
$allColumns = static fn (string $t, string $c): bool => true;

// ---- GR-2: version rule ----
check('MIN_GRCMANAGER is 2.117.3', GrcContract::MIN_GRCMANAGER === '2.117.3');
check('grcmanager 2.118.0 passes GR-2 (by contract)', Guards::grcmanagerVersion('2.118.0')['ok'] && Guards::grcmanagerByContract('2.118.0'));
check('grcmanager 2.120.4 and 3.0.0 pass GR-2 (by contract)', Guards::grcmanagerVersion('2.120.4')['ok'] && Guards::grcmanagerVersion('3.0.0')['ok']);
check('grcmanager 2.117.3 is tested, not by contract', Guards::grcmanagerVersion('2.117.3')['ok'] && !Guards::grcmanagerByContract('2.117.3'));
check('grcmanager 2.99.0.1266 (production build) stays tested', Guards::grcmanagerVersion('2.99.0.1266')['ok'] && !Guards::grcmanagerByContract('2.99.0.1266'));
check('grcmanager 2.117.2 and 2.111.0 are refused (older than the minimum, not tested)',
    !Guards::grcmanagerVersion('2.117.2')['ok'] && !Guards::grcmanagerVersion('2.111.0')['ok']);
check('the refusal names the minimum', str_contains(Guards::grcmanagerVersion('2.117.2')['reason'], '2.117.3'));
check('an unknown or odd version is refused', !Guards::grcmanagerVersion('')['ok'] && !Guards::grcmanagerVersion('dev')['ok']);
check('latest() keeps the newest three, oldest first',
    Guards::latest(Guards::TESTED_GRCMANAGER) === ['2.108.0', '2.110.0', '2.117.3']
    && Guards::latest(['0.4.0', '0.4.0-rc1', '0.3.2']) === ['0.3.2', '0.4.0-rc1', '0.4.0']
    && Guards::latest(['1.0.0']) === ['1.0.0']);

// ---- the contract against a grcmanager with the expected shape ----
$sources = ['sac_eol_pct', 'nvd_critical_os', 'backup_unprotected_pct', 'sophos_open_tickets', 'drill_overdue_actions',
    'risk_sync', 'backup_coverage_push', 'backup_report_file', 'code_repository', 'product_sbom', 'cve_tickets', GrcContract::ALL];
foreach ($sources as $s) {
    $g = GrcContract::check($s, $allColumns, $good);
    check("contract holds on the expected shape: $s", $g['ok'] && $g['reason'] === '');
}

// ---- each kind of change is refused, with a reason ----
$g = GrcContract::check('sac_eol_pct', $allColumns, $bad);
check('KRI sources: recordValue() date parameter changed type is refused',
    !$g['ok'] && str_contains($g['reason'], 'RiskIndicator::recordValue() parameter 2 is int, expected string'));
$g = GrcContract::check('risk_sync', $allColumns, $bad);
check('risk_sync: a status no longer offered is refused',
    !$g['ok'] && str_contains($g['reason'], 'Risk::getStatuses() no longer offers "in_treatment"'));
$g = GrcContract::check('backup_coverage_push', $allColumns, $bad);
check('backup_coverage_push: import() needing a new parameter is refused',
    !$g['ok'] && str_contains($g['reason'], 'BackupCoverage::import() needs 3 parameters'));
$g = GrcContract::check('code_repository', $allColumns, $bad);
check('code_repository: saveFor() no longer static is refused', !$g['ok'] && str_contains($g['reason'], 'saveFor() is not static'));
$g = GrcContract::check('product_sbom', $allColumns, $bad);
check('product_sbom: deleteSbom() gone is refused', !$g['ok'] && str_contains($g['reason'], 'ProductSbom::deleteSbom() missing'));
$g = GrcContract::check('cve_tickets', $allColumns, $bad);
check('cve_tickets: statements() parameter changed type is refused', !$g['ok'] && str_contains($g['reason'], 'statements() parameter 1 is string, expected int'));
$g = GrcContract::check('backup_report_file', $allColumns, $bad);
check('backup_report_file: directory() return type changed is refused',
    !$g['ok'] && str_contains($g['reason'], 'directory() returns string, expected ?string'));
check('a missing class is refused', str_contains(GrcContract::check('sac_eol_pct', $allColumns, '\\FakeGrc\\None\\')['reason'], 'class RiskIndicator missing'));
check('every reason starts with "grcmanager contract:"', str_starts_with(GrcContract::check('product_sbom', $allColumns, $bad)['reason'], 'grcmanager contract: '));

// ---- columns ----
$noUnit = static fn (string $t, string $c): bool => !($t === 'glpi_plugin_grcmanager_riskindicators' && $c === 'unit');
$g = GrcContract::check('sac_eol_pct', $noUnit, $good);
check('a missing KRI column is refused', !$g['ok'] && str_contains($g['reason'], 'glpi_plugin_grcmanager_riskindicators.unit missing'));
check('a KRI column does not concern product_sbom', GrcContract::check('product_sbom', $noUnit, $good)['ok']);
$noRepoUrl = static fn (string $t, string $c): bool => $c !== 'repository_url';
check('code_repository needs applicationsecurities.repository_url', !GrcContract::check('code_repository', $noRepoUrl, $good)['ok']);
$noStatus = static fn (string $t, string $c): bool => !($t === 'glpi_plugin_grcmanager_vexstatements' && $c === 'status');
check('cve_tickets needs vexstatements.status', !GrcContract::check('cve_tickets', $noStatus, $good)['ok']);
check('vexstatements.status does not concern product_sbom', GrcContract::check('product_sbom', $noStatus, $good)['ok']);
$noResidual = static fn (string $t, string $c): bool => $c !== 'residual_impact';
check('risk_sync needs risks.residual_impact', !GrcContract::check('risk_sync', $noResidual, $good)['ok']);
check('risks.entities_id is optional (RiskSync tests it itself)',
    !in_array('entities_id', GrcContract::columns('risk_sync')['glpi_plugin_grcmanager_risks'], true));

// ---- scope: sources only check what they use ----
check('KRI sources check no risk value list', GrcContract::values('sac_eol_pct') === []);
check('push sources check no KRI method', GrcContract::methods('backup_coverage_push')[0][0] === 'BackupCoverage');
check('ALL covers every class used',
    count(array_unique(array_column(GrcContract::methods(GrcContract::ALL), 0))) === 8);

done();
