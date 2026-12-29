<?php
// tests/guards_test.php — pure guard decision table, offline.
require __DIR__ . '/bootstrap.php';
require GRCBRIDGE_ROOT . '/src/Guards.php';
require_once GRCBRIDGE_ROOT . '/src/GithubSource.php';
require_once GRCBRIDGE_ROOT . '/src/GrcContract.php';
require_once GRCBRIDGE_ROOT . '/src/SourceContract.php';

use GlpiPlugin\Grcbridge\Guards;

// ---- GR-1: grcmanager classes ----
// (class_exists with autoload=false; Plugin::isPluginActive does not exist offline,
//  so we simulate by checking what the method returns when the class is missing.)

// The class does not exist offline -> guard fails.
$g = Guards::grcmanagerClasses();
check('GR-1 grcmanager classes fail offline (class missing)', !$g['ok']);
check('GR-1 reason names grcmanager plugin', str_contains($g['reason'], 'grcmanager plugin not active'));

// ---- GR-2: grcmanager version ----
$g = Guards::grcmanagerVersion('2.80.0');
check('GR-2 version 2.80.0 is tested', $g['ok'] && $g['reason'] === '');
check('GR-2 version 2.53.0 is no longer tested', !Guards::grcmanagerVersion('2.53.0')['ok']);
check('GR-2 version 2.40.0 is no longer tested', !Guards::grcmanagerVersion('2.40.0')['ok']);
check('GR-2 version 2.86.0 is tested', Guards::grcmanagerVersion('2.86.0')['ok']);
check('GR-2 version 2.106.0 is tested', Guards::grcmanagerVersion('2.106.0')['ok']);
check('GR-2 version 2.54.0 is NOT tested', !Guards::grcmanagerVersion('2.54.0')['ok']);

$g = Guards::grcmanagerVersion('2.39.0');
check('GR-2 version 2.39.0 is NOT tested', !$g['ok']);
check('GR-2 reason names the version', str_contains($g['reason'], '2.39.0'));

// ---- GR-3: source classes ----
$g = Guards::sourceClasses('sac_eol_pct');
check('GR-3 sac classes fail offline', !$g['ok']);

$g = Guards::sourceClasses('nvd_critical_os');
check('GR-3 nvd classes fail offline', !$g['ok']);

$g = Guards::sourceClasses('unknown_source');
check('GR-3 unknown source fails', !$g['ok']);

// ---- GR-4: KRI attributes ----
$g = Guards::kriAttributes(null);
check('GR-4 null KRI fails', !$g['ok']);
check('GR-4 null KRI reason', str_contains($g['reason'], 'not mapped'));

$g = Guards::kriAttributes(['kri_id' => 0, 'source' => 'manual', 'is_active' => 1]);
check('GR-4 kri_id=0 fails', !$g['ok']);

$g = Guards::kriAttributes(['id' => 5, 'source' => 'automatic', 'is_active' => 1]);
check('GR-4 non-manual source fails', !$g['ok']);

$g = Guards::kriAttributes(['id' => 5, 'source' => 'manual', 'is_active' => 0]);
check('GR-4 inactive KRI fails', !$g['ok']);

$g = Guards::kriAttributes(['id' => 5, 'source' => 'manual', 'is_active' => 1]);
check('GR-4 active manual KRI passes', $g['ok'] && $g['reason'] === '');

// ---- GR-5: nvd freshness ----
$g = Guards::nvdFresh(false, 'nvd_critical_os');
check('GR-5 nvd no OS data fails', !$g['ok']);
check('GR-5 reason', str_contains($g['reason'], 'no OS data yet'));

$g = Guards::nvdFresh(true, 'nvd_critical_os');
check('GR-5 nvd has OS data passes', $g['ok']);

$g = Guards::nvdFresh(false, 'sac_eol_pct');
check('GR-5 nvd freshness not applied to sac', $g['ok']);

// ---- GR-6: source plugins on a tested version (pure) ----
$ok = ['sac' => '1.8.0', 'riskregister' => '2.1.0', 'nvd' => '2.6.0'];
check('GR-6 sac source, tested versions pass', Guards::sourceVersions('sac_eol_pct', $ok)['ok']);
check('GR-6 nvd source, tested version passes', Guards::sourceVersions('nvd_critical_os', $ok)['ok']);

$g = Guards::sourceVersions('sac_eol_pct', ['sac' => '1.7.0', 'riskregister' => '2.1.0']);
check('GR-6 untested sac below the contract minimum fails', !$g['ok'] && str_contains($g['reason'], 'sac 1.7.0 not tested') && str_contains($g['reason'], 'before 1.8.1'));

$g = Guards::sourceVersions('sac_eol_pct', ['sac' => '1.8.0', 'riskregister' => '2.3.0']);
check('GR-6 untested riskregister fails', !$g['ok'] && str_contains($g['reason'], 'riskregister 2.3.0'));

$g = Guards::sourceVersions('sac_eol_pct', ['sac' => '1.8.1-rc1', 'riskregister' => '2.3.3-rc1']);
check('GR-6 sac 1.8.1-rc1 with riskregister 2.3.3-rc1 is tested (staging 2026-12-23)', $g['ok']);
$g = Guards::sourceVersions('sac_eol_pct', ['sac' => '1.8.1', 'riskregister' => '2.3.3']);
check('GR-6 sac 1.8.1 with riskregister 2.3.3 (finals of those rcs) is tested', $g['ok']);
// 0.1.3: newer than the tested lists passes GR-6 by contract; decide() then checks the contract (GR-6b).
$g = Guards::sourceVersions('sac_eol_pct', ['sac' => '1.8.2', 'riskregister' => '2.3.3']);
check('GR-6 sac 1.8.2 passes by contract', $g['ok']);
$g = Guards::sourceVersions('sac_eol_pct', ['sac' => '1.8.1', 'riskregister' => '2.3.4']);
check('GR-6 riskregister 2.3.4 passes by contract', $g['ok']);
$g = Guards::sourceVersions('sac_eol_pct', ['sac' => '1.8.2-rc1', 'riskregister' => '2.3.3']);
check('GR-6 an untested pre-release (1.8.2-rc1) is not accepted by contract, and says so', !$g['ok'] && str_contains($g['reason'], 'pre-releases must be tested'));

$g = Guards::sourceVersions('nvd_critical_os', ['nvd' => '2.7.1-rc1']);
check('GR-6 nvd 2.7.1-rc1 is tested (staging re-run 2026-11-14)', $g['ok']);
$g = Guards::sourceVersions('nvd_critical_os', ['nvd' => '2.7.0']);
check('GR-6 nvd 2.7.0 is tested (staging re-run 2026-11-14)', $g['ok']);
$g = Guards::sourceVersions('nvd_critical_os', ['nvd' => '2.7.2']);
check('GR-6 nvd 2.7.2 is NOT tested', !$g['ok']);

$g = Guards::sourceVersions('nvd_critical_os', []);
check('GR-6 unknown nvd version fails', !$g['ok'] && str_contains($g['reason'], 'unknown version'));

check('GR-6 nvd versions do not leak into sac source',
    !Guards::sourceVersions('sac_eol_pct', ['nvd' => '2.6.0'])['ok']);
check('GR-6 unknown source fails', !Guards::sourceVersions('x', $ok)['ok']);

// ---- risk_sync source ----
check('GR-3 risk_sync classes fail offline', !Guards::sourceClasses('risk_sync')['ok']);
check('GR-6 risk_sync needs a tested riskregister', Guards::sourceVersions('risk_sync', ['riskregister' => '2.1.0'])['ok'] && Guards::sourceVersions('risk_sync', ['riskregister' => '2.1.1'])['ok'] && Guards::sourceVersions('risk_sync', ['riskregister' => '2.2.0'])['ok']
    && !Guards::sourceVersions('risk_sync', ['riskregister' => '2.3.0'])['ok']
    && !Guards::sourceVersions('risk_sync', [])['ok']);

// ---- backup_coverage_push source ----
$g = Guards::sourceClasses('backup_coverage_push');
check('GR-3 backup_coverage_push classes fail offline', !$g['ok']);

$g = Guards::sourceVersions('backup_coverage_push', ['backupinfo' => '0.5.1']);
check('GR-6 backup_coverage_push tested backupinfo passes', $g['ok'] && $g['reason'] === '');

foreach (['0.5.2', '0.6.0-rc1', '0.6.0-rc2'] as $v) {
    check("GR-6 backup_coverage_push backupinfo $v passes", Guards::sourceVersions('backup_coverage_push', ['backupinfo' => $v])['ok']);
}
check('backup Api not available offline', !Guards::backupApiAvailable());

$g = Guards::sourceVersions('backup_coverage_push', ['backupinfo' => '0.5.3']);
check('GR-6 backup_coverage_push untested backupinfo fails', !$g['ok'] && str_contains($g['reason'], 'backupinfo 0.5.3 not tested'));

$g = Guards::sourceVersions('backup_coverage_push', []);
check('GR-6 backup_coverage_push unknown version fails', !$g['ok'] && str_contains($g['reason'], 'unknown version'));

// ---- decide(): full table ----
// Offline, Plugin::isPluginActive() always returns false, so decide() cannot
// reach the all-green path. Verify it fails gracefully at the first guard.
$d = Guards::decide([
    'source'          => 'sac_eol_pct',
    'grc_version'     => '2.80.0',
    'kri'             => ['kri_id' => 5, 'source' => 'manual', 'is_active' => 1],
    'nvd_has_os_data' => true,
]);
check('decide fails at grcmanager plugin guard offline', !$d['ok']);
check('decide reason names grcmanager plugin', str_contains($d['reason'], 'grcmanager plugin not active'));

$d = Guards::decide([
    'source'          => 'sac_eol_pct',
    'grc_version'     => '9.9.9',
    'kri'             => ['kri_id' => 5, 'source' => 'manual', 'is_active' => 1],
    'nvd_has_os_data' => true,
]);
check('decide bad grc version fails first', !$d['ok']);

$d = Guards::decide([
    'source'          => 'sac_eol_pct',
    'grc_version'     => '2.80.0',
    'kri'             => null,
    'nvd_has_os_data' => true,
]);
check('decide unmapped KRI fails', !$d['ok']);

// ---- sources without a KRI ----
check('push, risk_sync, the report file, code_repository, product_sbom and cve_tickets need no KRI', Guards::NO_KRI_SOURCES === ['risk_sync', 'backup_coverage_push', 'backup_report_file', 'code_repository', 'product_sbom', 'cve_tickets']);
// 0.1.5: cve_tickets runs only with the githubrepos Api (no version list, no legacy path).
check('cve_tickets: githubrepos Api revision 1 opens it', Guards::sourceVersions('cve_tickets', ['githubrepos' => '0.2.0'], 0, 0, 1)['ok']);
check('cve_tickets: no githubrepos version opens it without the Api', !Guards::sourceVersions('cve_tickets', ['githubrepos' => '0.3.0'])['ok']
    && !Guards::sourceVersions('cve_tickets', ['githubrepos' => '0.2.0'])['ok']);
check('cve_tickets: other Api revisions do not open it', !Guards::sourceVersions('cve_tickets', ['githubrepos' => ''], 9, 9, 0)['ok']);
check('cve_tickets classes fail offline (githubrepos not active)', str_contains(Guards::sourceClasses('cve_tickets')['reason'], 'githubrepos plugin not active'));
// rc29: code_repository is gated by the githubrepos version list (no Api contract there).
check('code_repository: githubrepos 0.2.0 is tested', Guards::sourceVersions('code_repository', ['githubrepos' => '0.2.0'])['ok']);
check('code_repository: githubrepos 0.1.9 is not tested', !Guards::sourceVersions('code_repository', ['githubrepos' => '0.1.9'])['ok']);
check('code_repository: no githubrepos version is not tested', !Guards::sourceVersions('code_repository', [])['ok']);
check('code_repository: no backupinfo or sophosinfo Api revision opens it', !Guards::sourceVersions('code_repository', ['githubrepos' => ''], 9, 9)['ok']);
check('code_repository classes fail offline (githubrepos not active)', str_contains(Guards::sourceClasses('code_repository')['reason'], 'githubrepos plugin not active'));
check('0.3.1 accepted for coverage and tickets',
    Guards::sourceVersions('sophos_uncovered_pct', ['sophosinfo' => '0.3.1'])['ok']
    && Guards::sourceVersions('sophos_open_tickets', ['sophosinfo' => '0.3.1'])['ok']);

// ---- backupinfo with the Api: the revision is the guard, not the version list ----
foreach (['backup_unprotected_pct', 'backup_coverage_push'] as $source) {
    check("$source: Api revision 1 accepts an unlisted backupinfo",
        Guards::sourceVersions($source, ['backupinfo' => '0.6.0-rc6'], 1)['ok']);
    check("$source: without the Api an unlisted backupinfo is refused",
        !Guards::sourceVersions($source, ['backupinfo' => '0.6.0-rc6'], 0)['ok']);
}
check('the backup Api revision does not open other sources',
    !Guards::sourceVersions('risk_sync', ['riskregister' => '2.0.9'], 1)['ok']);
check('grcmanager 2.108.0 is tested', Guards::grcmanagerVersion('2.108.0')['ok']);
check('grcmanager 2.110.0 is tested, 2.109.0 is not', Guards::grcmanagerVersion('2.110.0')['ok'] && !Guards::grcmanagerVersion('2.109.0')['ok']);
check('grcmanager 2.117.3 is tested, 2.117.2 and 2.111.0 are not', Guards::grcmanagerVersion('2.117.3')['ok'] && !Guards::grcmanagerVersion('2.117.2')['ok'] && !Guards::grcmanagerVersion('2.111.0')['ok']);

check('sophosinfo 0.4.0-rc1 and 0.4.0 accepted for coverage and tickets without the Api (list fallback)',
    Guards::sourceVersions('sophos_stale_pct', ['sophosinfo' => '0.4.0-rc1'])['ok']
    && Guards::sourceVersions('sophos_open_tickets', ['sophosinfo' => '0.4.0'])['ok']
    && !Guards::sourceVersions('sophos_stale_pct', ['sophosinfo' => '0.4.1'])['ok']);
check('backupinfo 0.6.2-rc1 and 0.6.2 accepted without the Api (list fallback), 0.6.3 is not',
    Guards::sourceVersions('backup_unprotected_pct', ['backupinfo' => '0.6.2-rc1'])['ok']
    && Guards::sourceVersions('backup_coverage_push', ['backupinfo' => '0.6.2'])['ok']
    && !Guards::sourceVersions('backup_unprotected_pct', ['backupinfo' => '0.6.3'])['ok']);
check('sophosinfo 0.3.2 final accepted for coverage and tickets',
    Guards::sourceVersions('sophos_stale_pct', ['sophosinfo' => '0.3.2'])['ok']
    && Guards::sourceVersions('sophos_open_tickets', ['sophosinfo' => '0.3.2'])['ok']);
check('sophosinfo 0.3.2-rc2 accepted for coverage and tickets',
    Guards::sourceVersions('sophos_stale_pct', ['sophosinfo' => '0.3.2-rc2'])['ok']
    && Guards::sourceVersions('sophos_open_tickets', ['sophosinfo' => '0.3.2-rc2'])['ok']);
check('sophosinfo 0.3.2-rc1 accepted for coverage and tickets',
    Guards::sourceVersions('sophos_stale_pct', ['sophosinfo' => '0.3.2-rc1'])['ok']
    && Guards::sourceVersions('sophos_open_tickets', ['sophosinfo' => '0.3.2-rc1'])['ok']);
check('sophosinfo 0.3.3 is not listed', !Guards::sourceVersions('sophos_stale_pct', ['sophosinfo' => '0.3.3'])['ok']);

// rc27: sophosinfo with its public Api (VERSION 1) is accepted by Api::REVISION, not by version.
foreach (['sophos_uncovered_pct', 'sophos_unhealthy_pct', 'sophos_stale_pct'] as $src) {
    check("sophosinfo Api revision 1 accepts $src whatever the version",
        Guards::sourceVersions($src, ['sophosinfo' => '9.9.9'], 0, 1)['ok']
        && Guards::sourceVersions($src, [], 0, 3)['ok']);
    check("sophosinfo Api revision 0 falls back to the version list for $src",
        !Guards::sourceVersions($src, ['sophosinfo' => '9.9.9'], 0, 0)['ok']
        && Guards::sourceVersions($src, ['sophosinfo' => '0.3.2'], 0, 0)['ok']);
}
check('sophos_open_tickets needs Api revision 2 (revision 1 is not enough)',
    !Guards::sourceVersions('sophos_open_tickets', ['sophosinfo' => '9.9.9'], 0, 1)['ok']
    && Guards::sourceVersions('sophos_open_tickets', ['sophosinfo' => '9.9.9'], 0, 2)['ok']
    && Guards::sourceVersions('sophos_open_tickets', [], 0, 3)['ok']);
check('the sophos revision gate does not open other sources',
    !Guards::sourceVersions('sac_eol_pct', ['sac' => '1.0.0'], 0, 3)['ok']
    && !Guards::sourceVersions('drill_overdue_actions', [], 0, 3)['ok']);
check('sophos Api not available offline', Guards::sophosApiRevision() === 0);

done();
