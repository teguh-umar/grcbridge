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

use GlpiPlugin\Grcbridge\Aggregate\BackupUnprotectedPct;
use GlpiPlugin\Grcbridge\Aggregate\DrillOverdueActions;
use GlpiPlugin\Grcbridge\Aggregate\NvdCriticalOs;
use GlpiPlugin\Grcbridge\Aggregate\SacEolPercent;
use GlpiPlugin\Grcbridge\Guards;
use GlpiPlugin\Grcbridge\Writer;
use \Plugin;
use Toolbox;

final class Cron extends \CommonGLPI
{
    public static function getTypeName($nb = 0)
    {
        return 'GRC Bridge';
    }

    public static function cronInfo($name)
    {
        return match ($name) {
            'PushKri' => ['description' => __('Push SAC EOL %, nvd critical OS CVE, backup and drill KRIs, and Risk Register risks into grcmanager', 'grcbridge')],
            default   => [],
        };
    }

    /**
     * Cron entry point. Runs both mappings.
     *
     * @return int 1 when anything ran, 0 otherwise (CronTask contract)
     */
    public static function cronPushKri(\CronTask $task): int
    {
        $ran = 0;
        foreach (['sac_eol_pct', 'nvd_critical_os', 'backup_unprotected_pct', 'drill_overdue_actions', 'risk_sync'] as $source) {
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
        $result = BackupUnprotectedPct::calculate(BackupUnprotectedPct::read());

        if ($result['value'] === null) {
            Toolbox::logInFile('grcbridge', 'backup_unprotected_pct: ' . $result['message'] . "\n");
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
