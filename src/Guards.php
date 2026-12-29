<?php
// src/Guards.php — pure guard decision table. No DB writes; DB reads are done by
// the caller and passed in. Testable offline.
namespace GlpiPlugin\Grcbridge;

use \Plugin;

/**
 * Guard decisions for one mapping. Every guard returns ['ok' => bool, 'reason' => string].
 * decide() runs the full table and short-circuits on the first failure.
 */
final class Guards
{
    /**
     * 2.99.0.1266 is the production VM's test build (version string only in that zip; git says 2.99.0).
     * From 0.1.2 a grcmanager GrcContract::MIN_GRCMANAGER or later needs no entry here: the contract decides.
     */
    public const TESTED_GRCMANAGER = ['2.80.0', '2.86.0', '2.99.0.1266', '2.106.0', '2.107.0', '2.108.0', '2.110.0', '2.117.3'];
    /**
     * Source-plugin versions the bridge was verified against. Extend only with a new RC.
     * From 0.1.3 a riskregister or sac at SourceContract::MIN or later needs no entry here: the contract decides.
     */
    public const TESTED_SAC          = ['1.8.0', '1.8.1-rc1', '1.8.1'];
    public const TESTED_RISKREGISTER = ['2.1.0', '2.1.1', '2.2.0', '2.3.2', '2.3.3-rc1', '2.3.3'];
    public const TESTED_NVD          = ['2.6.0', '2.7.0', '2.7.1-rc1'];
    /**
     * 0.5.1-rc2 and 0.5.1 differ only in the version string and the changelog; 0.5.2 did not change
     * Policy, Rpo, Status or DbObjectStore (git diff). 0.6.0-rc1 adds the public Api; rc2 differs
     * from rc1 only in ConfigTab and the version. This list now matters only for a backupinfo without
     * the Api: with Api::REVISION >= 1 the revision is the guard (sourceVersions()).
     */
    public const TESTED_BACKUPINFO   = ['0.5.1-rc2', '0.5.1', '0.5.2', '0.6.0-rc1', '0.6.0-rc2', '0.6.2-rc1', '0.6.2'];
    public const TESTED_DRILLREPORT  = ['1.0.0'];
    /**
     * sophosinfo Api v1 first ships in 0.2.0. rc1 and 0.2.0 are listed ahead of the staging check (see CHANGELOG).
     * These lists now matter only for a sophosinfo whose Api is missing or has another VERSION: with
     * Api::VERSION 1 and REVISION >= 1 (coverage) or >= 2 (tickets) the revision is the guard (sourceVersions()).
     */
    public const TESTED_SOPHOSINFO   = ['0.2.0-rc1', '0.2.0-rc2', '0.2.0', '0.3.0-rc1', '0.3.0-rc2', '0.3.0', '0.3.1-rc1', '0.3.1', '0.3.2-rc1', '0.3.2-rc2', '0.3.2', '0.4.0-rc1', '0.4.0'];
    /** sophosinfo ships Api::ticketSummary() (revision 2) in 0.3.0. Listed ahead of the staging check, like the line above. */
    public const TESTED_SOPHOSINFO_TICKETS = ['0.3.0-rc1', '0.3.0', '0.3.1-rc1', '0.3.1', '0.3.2-rc1', '0.3.2-rc2', '0.3.2', '0.4.0-rc1', '0.4.0'];
    /**
     * githubrepos: repository links (RepoMap::links()) and their web address, read for code_repository (rc29).
     * From 0.1.4 these two lists matter only for a githubrepos without its public Api (0.3.0-rc3 and later ship
     * it): with Api::VERSION 1 and REVISION >= 1 the revision is the guard (sourceVersions(), GithubSource).
     */
    public const TESTED_GITHUBREPOS  = ['0.2.0'];
    /**
     * githubrepos: SupplyChain::links() and forRepo() (SBOM + open Dependabot alerts), read for product_sbom (rc31).
     * 0.3.0 is listed ahead of the staging check: a final is its confirmed rc with only the version changed.
     */
    public const TESTED_GITHUBREPOS_SBOM = ['0.3.0-rc1', '0.3.0'];
    /** Sources that write to no KRI: the guard asks for none, and the settings page offers none. */
    public const NO_KRI_SOURCES = ['risk_sync', 'backup_coverage_push', 'backup_report_file', 'code_repository', 'product_sbom', 'cve_tickets'];

    /**
     * Installed version of a plugin ('' when unknown or not active). Plugin::getInfo()
     * raises a User Warning for a plugin whose setup is not loaded, so ask only active ones.
     */
    public static function pluginVersion(string $plugin): string
    {
        if (!Plugin::isPluginActive($plugin)) {
            return '';
        }
        $info = Plugin::getInfo($plugin);

        return is_array($info) ? (string) ($info['version'] ?? '') : '';
    }

    /**
     * GR-6: the source plugins are on a tested version. PURE.
     *
     * @param array<string,string> $versions plugin key => installed version
     */
    public static function sourceVersions(string $source, array $versions, int $backupApiRevision = 0, int $sophosApiRevision = 0, int $githubApiRevision = 0): array
    {
        // 0.1.4: githubrepos' public Api is the same kind of contract; both sources need revision 1.
        // 0.1.5: cve_tickets has no legacy path: it needs the Api (the version list below is empty).
        if (in_array($source, ['code_repository', 'product_sbom', 'cve_tickets'], true) && $githubApiRevision >= 1) {
            return ['ok' => true, 'reason' => ''];
        }

        // sophosinfo's public Api is the same kind of contract (VERSION 1, REVISION only goes up): the
        // coverage sources need revision 1, the ticket source revision 2 (ticketSummary()).
        if (in_array($source, ['sophos_uncovered_pct', 'sophos_unhealthy_pct', 'sophos_stale_pct'], true) && $sophosApiRevision >= 1) {
            return ['ok' => true, 'reason' => ''];
        }
        if ($source === 'sophos_open_tickets' && $sophosApiRevision >= 2) {
            return ['ok' => true, 'reason' => ''];
        }

        // backupinfo's public Api is a contract (REVISION only goes up, keys are only added), so a
        // new backupinfo release needs no grcbridge release.
        if ($backupApiRevision >= 1 && in_array($source, ['backup_unprotected_pct', 'backup_coverage_push', 'backup_report_file'], true)) {
            return ['ok' => true, 'reason' => ''];
        }

        $need = match ($source) {
            'sac_eol_pct'     => ['sac' => self::TESTED_SAC, 'riskregister' => self::TESTED_RISKREGISTER],
            'nvd_critical_os' => ['nvd' => self::TESTED_NVD],
            'risk_sync'       => ['riskregister' => self::TESTED_RISKREGISTER],
            'backup_unprotected_pct' => ['backupinfo' => self::TESTED_BACKUPINFO],
            'backup_coverage_push' => ['backupinfo' => self::TESTED_BACKUPINFO],
            // The report file needs the Api (the 0.5.x classes have no file-ready rows), so a backupinfo
            // without it never passes; with Api::REVISION >= 1 it is accepted above.
            'backup_report_file' => ['backupinfo' => []],
            'drill_overdue_actions' => ['drillreport' => self::TESTED_DRILLREPORT],
            'code_repository' => ['githubrepos' => self::TESTED_GITHUBREPOS],
            'product_sbom'    => ['githubrepos' => self::TESTED_GITHUBREPOS_SBOM],
            'cve_tickets'     => ['githubrepos' => []],
            'sophos_uncovered_pct', 'sophos_unhealthy_pct', 'sophos_stale_pct' => ['sophosinfo' => self::TESTED_SOPHOSINFO],
            'sophos_open_tickets' => ['sophosinfo' => self::TESTED_SOPHOSINFO_TICKETS],
            default           => null,
        };
        if ($need === null) {
            return ['ok' => false, 'reason' => sprintf('unknown source %s', $source)];
        }
        foreach ($need as $plugin => $tested) {
            $v = (string) ($versions[$plugin] ?? '');
            // 0.1.3: riskregister and sac from SourceContract::MIN pass here; decide() then checks their contract (GR-6b).
            if (!in_array($v, $tested, true) && !SourceContract::byContract($plugin, $v, $tested)) {
                $reason = sprintf('%s %s not tested', $plugin, $v === '' ? '(unknown version)' : $v);
                if (isset(SourceContract::MIN[$plugin]) && $v !== '') {
                    $reason .= preg_match('/^\d+(\.\d+)+$/', $v) !== 1 && version_compare($v, SourceContract::MIN[$plugin], '>=')
                        ? ' (pre-releases must be tested)'
                        : sprintf(' (versions before %s must be tested)', SourceContract::MIN[$plugin]);
                }

                return ['ok' => false, 'reason' => $reason];
            }
        }

        return ['ok' => true, 'reason' => ''];
    }

    /** Tested list of a source plugin that has a SourceContract (settings page and GR-6b). */
    public static function testedFor(string $plugin): array
    {
        return match ($plugin) {
            'riskregister' => self::TESTED_RISKREGISTER,
            'sac'          => self::TESTED_SAC,
            default        => [],
        };
    }

    /**
     * GR-6b: every source plugin of $source that passed GR-6 by contract (not tested, SourceContract::MIN or
     * later) still has everything grcbridge uses.
     *
     * @param array<string,string> $versions plugin key => installed version
     * @param callable(string,string):bool|null $fieldExists
     */
    public static function sourceContracts(string $source, array $versions, ?callable $fieldExists = null): array
    {
        foreach (SourceContract::SOURCES as $plugin => $sources) {
            if (!in_array($source, $sources, true)) {
                continue;
            }
            $v = (string) ($versions[$plugin] ?? '');
            if (!SourceContract::byContract($plugin, $v, self::testedFor($plugin))) {
                continue;
            }
            $g = SourceContract::check($plugin, $source, $fieldExists);
            if (!$g['ok']) {
                return $g;
            }
        }

        return ['ok' => true, 'reason' => ''];
    }

    /** GR-1: grcmanager plugin active, class loadable, recordValue() exists. */
    public static function grcmanagerClasses(): array
    {
        if (!Plugin::isPluginActive('grcmanager')) {
            return ['ok' => false, 'reason' => 'grcmanager plugin not active'];
        }
        if (!class_exists('\GlpiPlugin\Grcmanager\RiskIndicator')) {
            return ['ok' => false, 'reason' => 'grcmanager RiskIndicator class missing'];
        }
        if (!method_exists('\GlpiPlugin\Grcmanager\RiskIndicator', 'recordValue')) {
            return ['ok' => false, 'reason' => 'grcmanager RiskIndicator::recordValue() missing'];
        }

        return ['ok' => true, 'reason' => ''];
    }

    /**
     * GR-2: grcmanager version is in the tested list, or is GrcContract::MIN_GRCMANAGER or later (then
     * decide() checks the contract of the source, GR-2b). PURE.
     */
    public static function grcmanagerVersion(string $version): array
    {
        if (in_array($version, self::TESTED_GRCMANAGER, true) || self::grcmanagerByContract($version)) {
            return ['ok' => true, 'reason' => ''];
        }

        return ['ok' => false, 'reason' => sprintf('grcmanager %s not tested (versions before %s must be tested)',
            $version === '' ? '(unknown version)' : $version, GrcContract::MIN_GRCMANAGER)];
    }

    /** The version is not in the tested list but is new enough to be accepted by contract. PURE. */
    public static function grcmanagerByContract(string $version): bool
    {
        return $version !== ''
            && !in_array($version, self::TESTED_GRCMANAGER, true)
            && preg_match('/^\d+(\.\d+)+/', $version) === 1
            && version_compare($version, GrcContract::MIN_GRCMANAGER, '>=');
    }

    /**
     * The newest $n versions of a list, oldest first (settings page). PURE.
     *
     * @param list<string> $versions
     * @return list<string>
     */
    public static function latest(array $versions, int $n = 3): array
    {
        $v = array_values(array_unique($versions));
        usort($v, 'version_compare');

        return array_slice($v, -$n);
    }

    /** backupinfo has its public contract Api (0.6.0 and later). Without it the 0.5.x classes are read. */
    public static function backupApiAvailable(): bool
    {
        return self::backupApiRevision() >= 1;
    }

    /** Api::REVISION of backupinfo, 0 when there is no Api (or the plugin is not loaded). */
    public static function backupApiRevision(): int
    {
        return class_exists('\\GlpiPlugin\\Backupinfo\\Api') && defined('\\GlpiPlugin\\Backupinfo\\Api::REVISION')
            ? (int) constant('\\GlpiPlugin\\Backupinfo\\Api::REVISION')
            : 0;
    }

    /**
     * Api::REVISION of sophosinfo, 0 when there is no Api, the plugin is not loaded, or its Api::VERSION is
     * not 1 (VERSION changes only on a breaking change: then the version list decides again).
     */
    public static function sophosApiRevision(): int
    {
        if (!class_exists('\\GlpiPlugin\\Sophosinfo\\Api')
            || !defined('\\GlpiPlugin\\Sophosinfo\\Api::VERSION')
            || !defined('\\GlpiPlugin\\Sophosinfo\\Api::REVISION')
            || (int) constant('\\GlpiPlugin\\Sophosinfo\\Api::VERSION') !== 1) {
            return 0;
        }

        return (int) constant('\\GlpiPlugin\\Sophosinfo\\Api::REVISION');
    }

    /** GR-3: source-plugin classes exist for the given source. */
    public static function sourceClasses(string $source): array
    {
        switch ($source) {
            case 'sac_eol_pct':
                if (!Plugin::isPluginActive('sac')) {
                    return ['ok' => false, 'reason' => 'sac plugin not active'];
                }
                if (!Plugin::isPluginActive('riskregister')) {
                    return ['ok' => false, 'reason' => 'riskregister plugin not active'];
                }
                if (!class_exists('\GlpiPlugin\Riskregister\Finding')) {
                    return ['ok' => false, 'reason' => 'riskregister Finding class missing'];
                }
                if (!class_exists('\GlpiPlugin\Riskregister\Finding_Item')) {
                    return ['ok' => false, 'reason' => 'riskregister Finding_Item class missing'];
                }
                break;

            case 'nvd_critical_os':
                if (!Plugin::isPluginActive('nvd')) {
                    return ['ok' => false, 'reason' => 'nvd plugin not active'];
                }
                if (!class_exists('PluginNvdCpe')) {
                    return ['ok' => false, 'reason' => 'nvd PluginNvdCpe class missing'];
                }
                if (!class_exists('PluginNvdDatabaseutils')) {
                    return ['ok' => false, 'reason' => 'nvd PluginNvdDatabaseutils class missing'];
                }
                if (!class_exists('PluginNvdCverecord')) {
                    return ['ok' => false, 'reason' => 'nvd PluginNvdCverecord class missing'];
                }
                break;

            case 'backup_unprotected_pct':
            case 'backup_coverage_push':
            case 'backup_report_file':
                if (!Plugin::isPluginActive('backupinfo')) {
                    return ['ok' => false, 'reason' => 'backupinfo plugin not active'];
                }
                if ($source === 'backup_report_file') {
                    if (!self::backupApiAvailable()) {
                        return ['ok' => false, 'reason' => 'backupinfo Api missing (the report file needs backupinfo 0.6.0 or later)'];
                    }
                    if (!method_exists('\\GlpiPlugin\\Backupinfo\\Api', 'backupObjects')) {
                        return ['ok' => false, 'reason' => 'backupinfo Api::backupObjects() missing'];
                    }
                    foreach (['\\GlpiPlugin\\Grcmanager\\Config\\EvidenceSourceSettings' => ['directory', 'relativeDir', 'base'],
                        '\\GlpiPlugin\\Grcmanager\\Services\\Evidence\\EvidenceSourceFolder' => ['ensure']] as $cls => $methods) {
                        if (!class_exists($cls)) {
                            return ['ok' => false, 'reason' => 'grcmanager evidence folder missing (needs grcmanager 2.109.0 or later)'];
                        }
                        foreach ($methods as $method) {
                            if (!method_exists($cls, $method)) {
                                return ['ok' => false, 'reason' => 'grcmanager evidence folder ' . $method . '() missing'];
                            }
                        }
                    }
                    break;
                }
                if (!self::backupApiAvailable()) {
                    foreach (['Policy', 'Rpo', 'Sync\\DbObjectStore'] as $cls) {
                        if (!class_exists('\\GlpiPlugin\\Backupinfo\\' . $cls)) {
                            return ['ok' => false, 'reason' => 'backupinfo ' . $cls . ' class missing'];
                        }
                    }
                }
                if ($source === 'backup_unprotected_pct') {
                    break;
                }
                if (!class_exists('\GlpiPlugin\Grcmanager\BackupCoverage')) {
                    return ['ok' => false, 'reason' => 'grcmanager BackupCoverage class missing'];
                }
                if (!method_exists('\GlpiPlugin\Grcmanager\BackupCoverage', 'import')) {
                    return ['ok' => false, 'reason' => 'grcmanager BackupCoverage::import() missing'];
                }
                break;

            case 'sophos_uncovered_pct':
            case 'sophos_unhealthy_pct':
            case 'sophos_stale_pct':
                if (!Plugin::isPluginActive('sophosinfo')) {
                    return ['ok' => false, 'reason' => 'sophosinfo plugin not active'];
                }
                if (!class_exists('\\GlpiPlugin\\Sophosinfo\\Api')) {
                    return ['ok' => false, 'reason' => 'sophosinfo Api class missing'];
                }
                if (!method_exists('\\GlpiPlugin\\Sophosinfo\\Api', 'coverageSummary')) {
                    return ['ok' => false, 'reason' => 'sophosinfo Api::coverageSummary() missing'];
                }
                if (!defined('\\GlpiPlugin\\Sophosinfo\\Api::VERSION')
                    || (int) constant('\\GlpiPlugin\\Sophosinfo\\Api::VERSION') < 1) {
                    return ['ok' => false, 'reason' => 'sophosinfo Api version below 1'];
                }
                break;

            case 'sophos_open_tickets':
                if (!Plugin::isPluginActive('sophosinfo')) {
                    return ['ok' => false, 'reason' => 'sophosinfo plugin not active'];
                }
                if (!class_exists('\\GlpiPlugin\\Sophosinfo\\Api')) {
                    return ['ok' => false, 'reason' => 'sophosinfo Api class missing'];
                }
                if (!method_exists('\\GlpiPlugin\\Sophosinfo\\Api', 'ticketSummary')) {
                    return ['ok' => false, 'reason' => 'sophosinfo Api::ticketSummary() missing'];
                }
                if (!defined('\\GlpiPlugin\\Sophosinfo\\Api::REVISION')
                    || (int) constant('\\GlpiPlugin\\Sophosinfo\\Api::REVISION') < 2) {
                    return ['ok' => false, 'reason' => 'sophosinfo Api revision below 2'];
                }
                break;

            case 'drill_overdue_actions':
                if (!Plugin::isPluginActive('drillreport')) {
                    return ['ok' => false, 'reason' => 'drillreport plugin not active'];
                }
                if (!class_exists('\\GlpiPlugin\\Drillreport\\Action')) {
                    return ['ok' => false, 'reason' => 'drillreport Action class missing'];
                }
                break;

            case 'code_repository':
                if (!Plugin::isPluginActive('githubrepos')) {
                    return ['ok' => false, 'reason' => 'githubrepos plugin not active'];
                }
                if (GithubSource::apiRevision() >= 1) {
                    $g = GithubSource::checkMethods('code_repository');
                    if (!$g['ok']) {
                        return $g;
                    }
                } elseif (!method_exists('\\GlpiPlugin\\Githubrepos\\RepoMap', 'links')) {
                    return ['ok' => false, 'reason' => 'githubrepos RepoMap::links() missing'];
                }
                if (GithubSource::apiRevision() < 1 && !class_exists('\\GlpiPlugin\\Githubrepos\\Repo')) {
                    return ['ok' => false, 'reason' => 'githubrepos Repo class missing'];
                }
                foreach (['getForAppliance', 'saveFor', 'getTable'] as $method) {
                    if (!method_exists('\\GlpiPlugin\\Grcmanager\\ApplicationSecurity', $method)) {
                        return ['ok' => false, 'reason' => 'grcmanager ApplicationSecurity::' . $method . '() missing'];
                    }
                }
                break;

            case 'product_sbom':
                if (!Plugin::isPluginActive('githubrepos')) {
                    return ['ok' => false, 'reason' => 'githubrepos plugin not active'];
                }
                if (GithubSource::apiRevision() >= 1) {
                    $g = GithubSource::checkMethods('product_sbom');
                    if (!$g['ok']) {
                        return $g;
                    }
                } else {
                    foreach (['links', 'forRepo'] as $method) {
                        if (!method_exists('\\GlpiPlugin\\Githubrepos\\SupplyChain', $method)) {
                            return ['ok' => false, 'reason' => 'githubrepos SupplyChain::' . $method . '() missing (needs githubrepos 0.3.0)'];
                        }
                    }
                    if (!class_exists('\\GlpiPlugin\\Githubrepos\\Repo')) {
                        return ['ok' => false, 'reason' => 'githubrepos Repo class missing'];
                    }
                }
                foreach (['importSbom', 'deleteSbom', 'applianceOfSbom'] as $method) {
                    if (!method_exists('\\GlpiPlugin\\Grcmanager\\ProductSbom', $method)) {
                        return ['ok' => false, 'reason' => 'grcmanager ProductSbom::' . $method . '() missing'];
                    }
                }
                break;

            case 'cve_tickets':
                if (!Plugin::isPluginActive('githubrepos')) {
                    return ['ok' => false, 'reason' => 'githubrepos plugin not active'];
                }
                if (GithubSource::apiRevision() < 1) {
                    return ['ok' => false, 'reason' => 'githubrepos Api missing (CVE tickets need githubrepos 0.3.0-rc3 or later)'];
                }
                $g = GithubSource::checkMethods('cve_tickets');
                if (!$g['ok']) {
                    return $g;
                }
                if (!method_exists('\\GlpiPlugin\\Grcmanager\\ProductSbom', 'statements')) {
                    return ['ok' => false, 'reason' => 'grcmanager ProductSbom::statements() missing'];
                }
                break;

            case 'risk_sync':
                if (!Plugin::isPluginActive('riskregister')) {
                    return ['ok' => false, 'reason' => 'riskregister plugin not active'];
                }
                if (!class_exists('\GlpiPlugin\Riskregister\Risk')) {
                    return ['ok' => false, 'reason' => 'riskregister Risk class missing'];
                }
                if (!class_exists('\GlpiPlugin\Grcmanager\Risk')) {
                    return ['ok' => false, 'reason' => 'grcmanager Risk class missing'];
                }
                break;

            default:
                return ['ok' => false, 'reason' => sprintf('unknown source %s', $source)];
        }

        return ['ok' => true, 'reason' => ''];
    }

    /** GR-4: the mapped KRI exists, source=manual, is_active=1. $kri is null when unmapped. */
    public static function kriAttributes(?array $kri): array
    {
        if ($kri === null || (int) ($kri['id'] ?? 0) <= 0) {
            return ['ok' => false, 'reason' => 'KRI not mapped'];
        }
        if ((string) ($kri['source'] ?? '') !== 'manual') {
            return ['ok' => false, 'reason' => sprintf('KRI #%d is not manual', (int) $kri['id'])];
        }
        if ((int) ($kri['is_active'] ?? 0) !== 1) {
            return ['ok' => false, 'reason' => sprintf('KRI #%d is inactive', (int) $kri['id'])];
        }

        return ['ok' => true, 'reason' => ''];
    }

    /** GR-5: nvd freshness — only relevant for nvd_critical_os. */
    public static function nvdFresh(bool $hasOsData, string $source): array
    {
        if ($source !== 'nvd_critical_os') {
            return ['ok' => true, 'reason' => ''];
        }
        if (!$hasOsData) {
            return ['ok' => false, 'reason' => 'nvd has no OS data yet'];
        }

        return ['ok' => true, 'reason' => ''];
    }

    /**
     * Full decision table for one mapping.
     *
     * @param array{
     *   source: string,
     *   grc_version: string,
     *   kri: array|null,
     *   nvd_has_os_data: bool,
     * } $ctx
     * @return array{ok: bool, reason: string}
     */
    public static function decide(array $ctx): array
    {
        $g = self::grcmanagerClasses();
        if (!$g['ok']) {
            return $g;
        }

        $g = self::grcmanagerVersion($ctx['grc_version']);
        if (!$g['ok']) {
            return $g;
        }

        $g = self::sourceClasses($ctx['source']);
        if (!$g['ok']) {
            return $g;
        }

        // GR-2b: an untested grcmanager runs only while everything this source uses is still there.
        if (self::grcmanagerByContract($ctx['grc_version'])) {
            $g = GrcContract::check($ctx['source'], $ctx['grc_field_exists'] ?? null);
            if (!$g['ok']) {
                return $g;
            }
        }

        $g = self::sourceVersions($ctx['source'], (array) ($ctx['source_versions'] ?? []), self::backupApiRevision(), self::sophosApiRevision(), GithubSource::apiRevision());
        if (!$g['ok']) {
            return $g;
        }

        // GR-6b: an untested riskregister or sac runs only while everything this source reads is still there.
        $g = self::sourceContracts($ctx['source'], (array) ($ctx['source_versions'] ?? []), $ctx['source_field_exists'] ?? null);
        if (!$g['ok']) {
            return $g;
        }

        // risk_sync feeds risks and backup_coverage_push feeds Backup coverage: no KRI to check.
        if (!in_array($ctx['source'], self::NO_KRI_SOURCES, true)) {
            $g = self::kriAttributes($ctx['kri']);
            if (!$g['ok']) {
                return $g;
            }
        }

        $g = self::nvdFresh($ctx['nvd_has_os_data'] ?? false, $ctx['source']);
        if (!$g['ok']) {
            return $g;
        }

        return ['ok' => true, 'reason' => ''];
    }
}
