<?php
// src/Aggregate/NvdCriticalOs.php
//
// Pure core: calculate() takes already-resolved critical pairs (testable offline)
// plus a thin read() reader that queries the database and calls the nvd helpers
// (staging-tested).
//
// nvd_critical_os = count of DISTINCT (computer, critical OS CVE) pairs.
//   For every Computer OS row (non-deleted, non-template, scoped states):
//     PluginNvdDatabaseutils::requestOSdata($row) -> [$n,$v,$k,$kv,$sp]
//     PluginNvdCpe::getOSInstallationData(...) -> null (unresolved) or ['configuration' => ...]
//     Join vulnerable_system_versions + vulnerabilities, keep CRITICAL severity
//       via PluginNvdCverecord::getCvssScoreSeverity($base_score) === 'CRITICAL'
//   Value = count of DISTINCT (computers_id, vuln_id) pairs.
namespace GlpiPlugin\Grcbridge\Aggregate;

final class NvdCriticalOs
{
    /**
     * PURE. Count DISTINCT (computer, CVE) pairs from already-resolved rows.
     *
     * @param list<array{items_id: int, vuln_id: int}> $criticalPairs  already filtered to CRITICAL severity
     * @return array{value: int, pairs: int, distinct: int}
     */
    public static function calculate(array $criticalPairs): array
    {
        $pairs   = [];
        $distinct = [];
        foreach ($criticalPairs as $p) {
            $pairs[(int) $p['items_id'] . '/' . (int) $p['vuln_id']] = true;
            $distinct[(int) $p['vuln_id']] = true;
        }

        return [
            'value'   => count($pairs),
            'pairs'   => count($pairs),
            'distinct' => count($distinct),
        ];
    }

    /**
     * Thin reader: queries the database and calls the nvd helpers, returning
     * resolved critical pairs plus resolved/unresolved counts.
     * Staging-tested only; never runs offline.
     *
     * @return array{
     *   criticalPairs: list<array{items_id: int, vuln_id: int}>,
     *   resolved: int,
     *   unresolved: int
     * }
     */
    public static function read(): array
    {
        global $DB;

        $criticalPairs = [];
        $resolved = 0;
        $unresolved = 0;

        // nvd's own scope: when states are configured, only Computers in those states
        // count (like nvd's collectors). states_id lives on glpi_computers, NOT on
        // glpi_items_operatingsystems. Empty list = no state exclusion.
        $scoped = (array) \PluginNvdDatabaseutils::getScopedStateIDs();

        foreach ($DB->request([
            'SELECT' => ['items_id', 'operatingsystems_id', 'operatingsystemversions_id',
                         'operatingsystemkernelversions_id', 'operatingsystemservicepacks_id'],
            'FROM'   => 'glpi_items_operatingsystems',
            'WHERE'  => ['itemtype' => 'Computer'],
        ]) as $row) {
            $computerId = (int) $row['items_id'];

            // Computer must be non-deleted, non-template (and in nvd's scoped states).
            $computerWhere = ['id' => $computerId, 'is_deleted' => 0, 'is_template' => 0];
            if ($scoped !== []) {
                $computerWhere['states_id'] = $scoped;
            }
            $c = $DB->request([
                'FROM'  => 'glpi_computers',
                'WHERE' => $computerWhere,
            ]);
            if (!count($c)) {
                continue;
            }

            [$n, $v, $kn, $kv, $sp] = \PluginNvdDatabaseutils::requestOSdata($row);
            $d = \PluginNvdCpe::getOSInstallationData($n, $v, $kn, $kv, $sp);
            if ($d === null) {
                $unresolved++;
                continue;
            }
            $resolved++;

            foreach ($DB->request([
                'SELECT'  => ['sv.vuln_id', 'v.base_score'],
                'FROM'    => 'glpi_plugin_nvd_vulnerable_system_versions AS sv',
                'INNER JOIN' => ['glpi_plugin_nvd_vulnerabilities AS v' => ['ON' => ['sv' => 'vuln_id', 'v' => 'id']]],
                'WHERE'   => ['sv.system_configuration' => $d['configuration']],
            ]) as $x) {
                $baseScore = (float) ($x['base_score'] ?? 0.0);
                if (\PluginNvdCverecord::getCvssScoreSeverity($baseScore) === 'CRITICAL') {
                    $criticalPairs[] = [
                        'items_id' => $computerId,
                        'vuln_id'  => (int) $x['vuln_id'],
                    ];
                }
            }
        }

        return [
            'criticalPairs' => $criticalPairs,
            'resolved'      => $resolved,
            'unresolved'    => $unresolved,
        ];
    }
}
