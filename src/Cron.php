<?php
// src/Cron.php
//
// PushKri cron task (daily, MODE_EXTERNAL) plus runMapping(), the single code path
// shared by the cron and the "Run now" button. One mapping at a time; one failure
// never stops the other (suite pattern).
//
// Runs without a logged-in user: Session::getLoginUserID() is false -> users_id = 0.
// Uses $automatic = true (stored is_automatic = 1).
namespace GlpiPlugin\Grcbridge;

use GlpiPlugin\Grcbridge\Aggregate\BackupCoveragePush;
use GlpiPlugin\Grcbridge\Aggregate\BackupReportFile;
use GlpiPlugin\Grcbridge\Aggregate\BackupUnprotectedPct;
use GlpiPlugin\Grcbridge\Aggregate\DrillOverdueActions;
use GlpiPlugin\Grcbridge\Aggregate\NvdCriticalOs;
use GlpiPlugin\Grcbridge\Aggregate\SacEolPercent;
use GlpiPlugin\Grcbridge\Aggregate\SophosKri;
use GlpiPlugin\Grcbridge\Aggregate\SophosOpenTickets;
use GlpiPlugin\Grcbridge\Guards;
use GlpiPlugin\Grcbridge\Writer;
use \Plugin;
use \Session;
use Toolbox;

final class Cron extends \CommonGLPI
{
    /**
     * Sources the daily task runs. backup_coverage_push is not one of them: grcmanager accepts that
     * import only in a user session. An inactive mapping is skipped without a write.
     */
    public const DAILY_SOURCES = [
        'sac_eol_pct', 'nvd_critical_os', 'backup_unprotected_pct', 'drill_overdue_actions',
        'sophos_uncovered_pct', 'sophos_unhealthy_pct', 'sophos_stale_pct', 'sophos_open_tickets',
        'risk_sync', 'backup_report_file', 'code_repository', 'product_sbom', 'cve_tickets',
    ];

    public static function getTypeName($nb = 0)
    {
        return 'GRC Bridge';
    }

    public static function cronInfo($name)
    {
        return match ($name) {
            'PushKri' => ['description' => __('Push SAC EOL %, nvd critical OS CVE, backup, drill and Sophos KRIs, and Risk Register risks into grcmanager, write the daily backup report file, fill empty code repository addresses, import product SBOMs, and open tickets for critical and high Dependabot alerts', 'grcbridge')],
            default   => [],
        };
    }

    /**
     * Cron entry point. Runs every source in DAILY_SOURCES.
     *
     * @return int 1 when anything ran, 0 otherwise (CronTask contract)
     */
    public static function cronPushKri(\CronTask $task): int
    {
        $ran = 0;
        foreach (self::DAILY_SOURCES as $source) {
            try {
                $res = self::runMappingBySource($source);
                $ran++;
                $task->log(sprintf('%s: %s', $source, $res['message']));
            } catch (\Throwable $e) {
                Toolbox::logInFile('grcbridge', sprintf(
                    "cron PushKri source=%s: %s\n", $source, $e->getMessage()
                ));
                $task->log(sprintf('%s: error — %s', $source, $e->getMessage()));
                self::markMappingBySource($source, 'error', null, $e->getMessage());
            }
        }

        $task->setVolume($ran);
        return $ran > 0 ? 1 : 0;
    }

    /**
     * Shared code path: run one mapping by source name. Used by the cron and by
     * front/cron.php ("Run now").
     *
     * @return array{ok: bool, status: string, message: string}
     */
    public static function runMappingBySource(string $source): array
    {
        global $DB;

        // Load the mapping row.
        $mapping = $DB->request([
            'FROM'  => 'glpi_plugin_grcbridge_mappings',
            'WHERE' => ['source' => $source],
        ])->current();

        if ($mapping === false || $mapping === null) {
            return ['ok' => false, 'status' => 'skipped',
                'message' => sprintf('no mapping for source %s', $source)];
        }
        $mappingId = (int) $mapping['id'];

        // Not active: skipped, no write.
        if ((int) ($mapping['is_active'] ?? 0) !== 1) {
            return ['ok' => false, 'status' => 'skipped',
                'message' => 'mapping inactive'];
        }

        // ---- Guards (decision table) ----
        $grcVersion = self::grcmanagerVersion();

        $ctx = [
            'source'           => $source,
            'grc_version'      => $grcVersion,
            'source_versions'  => [
                'sac'          => Guards::pluginVersion('sac'),
                'riskregister' => Guards::pluginVersion('riskregister'),
                'nvd'          => Guards::pluginVersion('nvd'),
                'backupinfo'   => Guards::pluginVersion('backupinfo'),
                'drillreport'  => Guards::pluginVersion('drillreport'),
                'sophosinfo'   => Guards::pluginVersion('sophosinfo'),
                'githubrepos'  => Guards::pluginVersion('githubrepos'),
            ],
            'kri'            => self::loadKriRow((int) ($mapping['kri_id'] ?? 0)),
            'nvd_has_os_data'  => $source === 'nvd_critical_os' ? self::nvdHasOsData() : true,
        ];
        $guard = Guards::decide($ctx);
        if (!$guard['ok']) {
            self::markMapping($mappingId, 'skipped', null, $guard['reason']);
            return ['ok' => false, 'status' => 'skipped', 'message' => $guard['reason']];
        }

        // ---- Compute the aggregate ----
        try {
            if ($source === 'sac_eol_pct') {
                $res = self::runSacEol($mapping, $mappingId);
            } elseif ($source === 'risk_sync') {
                $res = RiskSync::run();
            } elseif ($source === 'backup_unprotected_pct') {
                $res = self::runBackupUnprotected($mapping, $mappingId);
            } elseif ($source === 'drill_overdue_actions') {
                $res = self::runDrillOverdue($mapping, $mappingId);
            } elseif ($source === 'backup_coverage_push') {
                $res = self::runBackupCoveragePush($mapping, $mappingId);
            } elseif ($source === 'backup_report_file') {
                $res = self::runBackupReportFile();
            } elseif ($source === 'code_repository') {
                $res = CodeRepository::run();
            } elseif ($source === 'product_sbom') {
                $res = ProductSbomPush::run();
            } elseif ($source === 'cve_tickets') {
                $res = CveTickets::run();
            } elseif (in_array($source, SophosKri::METRICS, true)) {
                $res = self::runSophos($source, $mapping);
            } elseif ($source === 'sophos_open_tickets') {
                $res = self::runSophosTickets($mapping);
            } else {
                $res = self::runNvdCriticalOs($mapping, $mappingId);
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('grcbridge', sprintf(
                "runMapping source=%s: %s\n", $source, $e->getMessage()
            ));
            self::markMapping($mappingId, 'error', null, $e->getMessage());
            return ['ok' => false, 'status' => 'error', 'message' => $e->getMessage()];
        }

        self::markMapping($mappingId, $res['status'], $res['value'], $res['message']);
        return $res;
    }

    /**
     * Run now handler: one mapping by id (POST from front/cron.php).
     *
     * @return array{ok: bool, status: string, message: string}
     */
    public static function runMappingById(int $mappingId): array
    {
        global $DB;

        $mapping = $DB->request([
            'FROM'  => 'glpi_plugin_grcbridge_mappings',
            'WHERE' => ['id' => $mappingId],
        ])->current();

        if ($mapping === false || $mapping === null) {
            return ['ok' => false, 'status' => 'skipped',
                'message' => sprintf('mapping #%d not found', $mappingId)];
        }

        return self::runMappingBySource((string) $mapping['source']);
    }

    /* ------------------------------------------------------------------ */
    /* Per-source runners                                                 */
    /* ------------------------------------------------------------------ */

    private static function runSacEol(array $mapping, int $mappingId): array
    {
        $data  = SacEolPercent::read();
        $result = SacEolPercent::calculate(
            $data['findings'],
            $data['findingItems'],
            $data['total_computers']
        );

        if ($result['value'] === null) {
            Toolbox::logInFile('grcbridge', "sac_eol_pct: " . $result['message'] . "\n");
            return ['ok' => false, 'status' => 'skipped', 'value' => null,
                'message' => $result['message']];
        }

        $today = date('Y-m-d');
        $write = Writer::write($mapping, (float) $result['value'], $today,
            $result['message'] . ' (hosts=' . $result['hosts'] . ', total=' . $result['total'] . ')');

        return [
            'ok'    => $write['ok'],
            'status'=> $write['status'],
            'value' => (float) $result['value'],
            'message'=> $write['message'],
        ];
    }

    private static function runBackupUnprotected(array $mapping, int $mappingId): array
    {
        if (Guards::backupApiAvailable()) {
            $counts = BackupUnprotectedPct::readApi();
            $stale  = BackupUnprotectedPct::notCurrent($counts, time());
            if ($stale !== '') {
                Toolbox::logInFile('grcbridge', 'backup_unprotected_pct: ' . $stale . "; not written\n");
                return ['ok' => false, 'status' => 'skipped', 'value' => null, 'message' => $stale . '; not written'];
            }
        } else {
            $counts = BackupUnprotectedPct::read();
        }
        $result = BackupUnprotectedPct::calculate($counts);

        if ($result['value'] === null) {
            Toolbox::logInFile('grcbridge', 'backup_unprotected_pct: ' . $result['message'] . "\n");
            return ['ok' => false, 'status' => 'skipped', 'value' => null, 'message' => $result['message']];
        }

        $write = Writer::write($mapping, (float) $result['value'], date('Y-m-d'), $result['message']);

        return ['ok' => $write['ok'], 'status' => $write['status'], 'value' => (float) $result['value'],
            'message' => $write['message'] . ' (' . $result['message'] . ')'];
    }

    private static function runSophos(string $source, array $mapping): array
    {
        $result = SophosKri::calculate($source, SophosKri::read(), time());

        if ($result['value'] === null) {
            Toolbox::logInFile('grcbridge', $source . ': ' . $result['message'] . "\n");
            return ['ok' => false, 'status' => 'skipped', 'value' => null, 'message' => $result['message']];
        }

        $write = Writer::write($mapping, (float) $result['value'], date('Y-m-d'), $result['message']);

        return ['ok' => $write['ok'], 'status' => $write['status'], 'value' => (float) $result['value'],
            'message' => $write['message'] . ' (' . $result['message'] . ')'];
    }

    /** Open Sophos tickets: the value is the count, the KRI value comment lists the ticket numbers. */
    private static function runSophosTickets(array $mapping): array
    {
        $result = SophosOpenTickets::calculate(SophosOpenTickets::read(), time());

        if ($result['value'] === null) {
            Toolbox::logInFile('grcbridge', 'sophos_open_tickets: ' . $result['message'] . "\n");
            return ['ok' => false, 'status' => 'skipped', 'value' => null, 'message' => $result['message']];
        }

        $write = Writer::write($mapping, (float) $result['value'], date('Y-m-d'), $result['message']);

        return ['ok' => $write['ok'], 'status' => $write['status'], 'value' => (float) $result['value'],
            'message' => $write['message'] . ' (' . $result['message'] . ')'];
    }

    private static function runDrillOverdue(array $mapping, int $mappingId): array
    {
        $result = DrillOverdueActions::calculate(DrillOverdueActions::read(date('Y-m-d')));
        $write  = Writer::write($mapping, $result['value'], date('Y-m-d'), $result['message']);

        return ['ok' => $write['ok'], 'status' => $write['status'], 'value' => $result['value'],
            'message' => $write['message'] . ' (' . $result['message'] . ')'];
    }

    /**
     * Push backup coverage rows (one per matched backupinfo object, active
     * entity only) into grcmanager's Backup coverage module via
     * BackupCoverage::import('other', $csv).
     *
     * Context check: grcmanager's import() needs a user session (it refuses
     * with 'rights' without one). A cron run (no session) never reaches here
     * — it is skipped with a message asking the admin to use "Run now".
     * Never fake a session, never switch users, never write grcmanager tables
     * directly.
     *
     * Run now (user session): also requires
     * \GlpiPlugin\Grcmanager\BackupCoverage::canManage().
     *
     * @return array{ok: bool, status: string, value: float|null, message: string}
     */
    private static function runBackupCoveragePush(array $mapping, int $mappingId): array
    {
        global $DB;

        // ---- Context check: user session required ----
        $userId = Session::getLoginUserID();
        if ($userId === false || $userId === 0) {
            return ['ok' => false, 'status' => 'skipped',
                'value' => null,
                'message' => 'needs "Run now" by an admin: grcmanager accepts this import only in a user session'];
        }

        // ---- Run now: require the grcmanager Backup coverage update right ----
        if (!\GlpiPlugin\Grcmanager\BackupCoverage::canManage()) {
            return ['ok' => false, 'status' => 'error',
                'value' => null,
                'message' => 'you need the grcmanager Backup coverage update right'];
        }

        // ---- Active entity only (v1). The message names it. ----
        $entityId = (int) Session::getActiveEntity();
        $entityRow = $DB->request([
            'SELECT' => ['name'],
            'FROM'   => 'glpi_entities',
            'WHERE'  => ['id' => $entityId],
        ])->current();
        $entityName = (string) ($entityRow['name'] ?? (string) $entityId);

        // ---- Read backupinfo data of Computers in the active entity ----
        if (Guards::backupApiAvailable()) {
            $answer = \GlpiPlugin\Backupinfo\Api::backupObjects([$entityId]);
            if (empty($answer['ok'])) {
                return ['ok' => false, 'status' => 'error', 'value' => null,
                    'message' => 'backupinfo Api: ' . (string) ($answer['error'] ?? 'no answer')];
            }
            // The import replaces the entity's rows: never replace them with data that is not current.
            $stale = BackupUnprotectedPct::notCurrent($answer, time());
            if ($stale !== '') {
                return ['ok' => false, 'status' => 'skipped', 'value' => null,
                    'message' => $stale . '; nothing imported'];
            }
            $rows = BackupCoveragePush::rowsFromApi((array) $answer['rows']);
        } else {
            $objects = (new \GlpiPlugin\Backupinfo\Sync\DbObjectStore())->matched();
            $rows = BackupCoveragePush::rows(self::filterByActiveEntity($objects, $entityId));
        }
        $csv = BackupCoveragePush::csv($rows);

        // ---- Call grcmanager's own import ----
        $result = \GlpiPlugin\Grcmanager\BackupCoverage::import('other', $csv);

        $imported = (int) ($result['imported'] ?? 0);
        $matched  = (int) ($result['matched'] ?? 0);
        $unmatched = (int) ($result['unmatched'] ?? 0);
        $errors   = (array) ($result['errors'] ?? []);

        if ($errors !== []) {
            $message = implode('; ', $errors);
            self::markMapping($mappingId, 'error', null, $message);
            return ['ok' => false, 'status' => 'error', 'value' => null, 'message' => $message];
        }

        $message = sprintf(
            'imported %d (matched %d, unmatched %d) for entity "%s"',
            $imported, $matched, $unmatched, $entityName
        );
        self::markMapping($mappingId, 'ok', (float) $imported, $message);

        return ['ok' => true, 'status' => 'ok', 'value' => (float) $imported, 'message' => $message];
    }

    /**
     * backup_report_file: today's backup report as a CSV in the "backup-report" sub-folder of grcmanager's
     * evidence folder. Needs no user session (the daily task runs it). Written only from current data
     * (same freshness rule as the KRI and the push) and only when there is at least one row. Nothing is
     * ever deleted. The folder is the one grcmanager's administrator set; it is created if missing, by
     * grcmanager's own rules (no "..", no link out of the base).
     *
     * @return array{ok: bool, status: string, value: float|null, message: string}
     */
    private static function runBackupReportFile(): array
    {
        $skip = static fn (string $why): array => ['ok' => false, 'status' => 'skipped', 'value' => null, 'message' => $why];

        $base = \GlpiPlugin\Grcmanager\Config\EvidenceSourceSettings::directory();
        if ($base === null) {
            return $skip('grcmanager evidence folder is not set (Setup > Plugins > GRC Manager > Connectors); nothing written');
        }
        $answer = \GlpiPlugin\Backupinfo\Api::backupObjects(null);
        if (empty($answer['ok'])) {
            return ['ok' => false, 'status' => 'error', 'value' => null,
                'message' => 'backupinfo Api: ' . (string) ($answer['error'] ?? 'no answer')];
        }
        $stale = BackupUnprotectedPct::notCurrent($answer, time());
        if ($stale !== '') {
            return $skip($stale . '; nothing written');
        }
        $rows = BackupCoveragePush::rowsFromApi((array) $answer['rows']);
        if ($rows === []) {
            return $skip('no backup object to report; nothing written');
        }
        $relative = \GlpiPlugin\Grcmanager\Config\EvidenceSourceSettings::relativeDir() . '/' . BackupReportFile::SUBFOLDER;
        $dir = \GlpiPlugin\Grcmanager\Services\Evidence\EvidenceSourceFolder::ensure(
            \GlpiPlugin\Grcmanager\Config\EvidenceSourceSettings::base(),
            $relative
        );
        if ($dir === null) {
            return ['ok' => false, 'status' => 'error', 'value' => null,
                'message' => 'cannot create or reach the evidence sub-folder ' . $relative];
        }
        // Defence in depth: the folder must really lie under GLPI_VAR_DIR and must not be a link.
        $realBase = realpath(\GlpiPlugin\Grcmanager\Config\EvidenceSourceSettings::base());
        $realDir = realpath($dir);
        if ($realBase === false || $realDir === false || is_link($dir)
            || !str_starts_with($realDir . DIRECTORY_SEPARATOR, rtrim($realBase, '/\\') . DIRECTORY_SEPARATOR)) {
            return ['ok' => false, 'status' => 'error', 'value' => null,
                'message' => 'the evidence sub-folder is not inside the GLPI files folder, or is a link; nothing written'];
        }
        $written = BackupReportFile::write($realDir, BackupCoveragePush::csv($rows), time());
        if (!$written['ok']) {
            return ['ok' => false, 'status' => 'error', 'value' => null, 'message' => $written['error']];
        }

        return ['ok' => true, 'status' => 'ok', 'value' => (float) count($rows),
            'message' => sprintf('wrote %d rows to %s/%s', count($rows), $relative, $written['file'])];
    }

    /**
     * Keep only objects whose matched GLPI item is in the given entity.
     * itemtype -> table map for the common backup targets (Computer first;
     * unknown itemtypes cannot be entity-checked and are skipped).
     *
     * @param list<array> $objects backupinfo DbObjectStore::matched() rows
     * @return list<array>
     */
    private static function filterByActiveEntity(array $objects, int $entityId): array
    {
        global $DB;

        $out = [];
        foreach ($objects as $obj) {
            $itemsId = (int) ($obj['items_id'] ?? 0);
            if ($itemsId <= 0) {
                continue;
            }
            $table = self::itemTable((string) ($obj['itemtype'] ?? ''));
            if ($table === null) {
                continue;
            }
            $row = $DB->request([
                'SELECT' => ['entities_id'],
                'FROM'   => $table,
                'WHERE'  => ['id' => $itemsId],
            ])->current();
            if ($row === false || $row === null) {
                continue;
            }
            if ((int) ($row['entities_id'] ?? 0) !== $entityId) {
                continue;
            }
            $out[] = $obj;
        }

        return $out;
    }

    private static function itemTable(string $itemtype): ?string
    {
        return match ($itemtype) {
            'Computer' => 'glpi_computers',
            default    => null,
        };
    }

    private static function runNvdCriticalOs(array $mapping, int $mappingId): array
    {
        $data  = NvdCriticalOs::read();
        $result = NvdCriticalOs::calculate($data['criticalPairs']);

        $today = date('Y-m-d');
        $comment = sprintf(
            '%d pairs, %d distinct CVEs, %d hosts resolved, %d without CPE',
            $result['pairs'], $result['distinct'], $data['resolved'], $data['unresolved']
        );

        $write = Writer::write($mapping, (float) $result['value'], $today, $comment);

        return [
            'ok'    => $write['ok'],
            'status'=> $write['status'],
            'value' => (float) $result['value'],
            'message'=> $write['message'] . ' (' . $comment . ')',
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Guard helpers                                                      */
    /* ------------------------------------------------------------------ */

    private static function grcmanagerVersion(): string
    {
        return Guards::pluginVersion('grcmanager');
    }

    private static function loadKriRow(int $kriId): ?array
    {
        if ($kriId <= 0) {
            return null;
        }
        global $DB;
        $row = $DB->request([
            'SELECT' => ['id', 'source', 'is_active'],
            'FROM'   => 'glpi_plugin_grcmanager_riskindicators',
            'WHERE'  => ['id' => $kriId],
        ])->current();
        return $row === false || $row === null ? null : $row;
    }

    private static function nvdHasOsData(): bool
    {
        global $DB;
        $row = $DB->request([
            'SELECT' => ['COUNT' => 'id AS c'],
            'FROM'   => 'glpi_plugin_nvd_vulnerable_system_versions',
        ])->current();
        return (int) ($row['c'] ?? 0) > 0;
    }

    /* ------------------------------------------------------------------ */
    /* Mapping row updates                                                */
    /* ------------------------------------------------------------------ */

    private static function markMapping(int $mappingId, string $status, ?float $value, string $message): void
    {
        Writer::updateMapping($mappingId, $status, $value, $message);
    }

    private static function markMappingBySource(string $source, string $status, ?float $value, string $message): void
    {
        global $DB;
        $row = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => 'glpi_plugin_grcbridge_mappings',
            'WHERE'  => ['source' => $source],
        ])->current();
        if ($row !== false && $row !== null) {
            Writer::updateMapping((int) $row['id'], $status, $value, $message);
        }
    }
}
