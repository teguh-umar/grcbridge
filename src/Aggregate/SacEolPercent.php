<?php
// src/Aggregate/SacEolPercent.php
//
// Pure core: calculate() takes already-read rows (testable offline) plus a thin
// read() reader that queries the database (staging-tested).
//
// sac_eol_pct = % of computers on an open, non-cleared SAC EOL finding.
//   Numerator: DISTINCT items_id of Finding_Item rows (itemtype='Computer')
//              linked to open SAC/eol findings not carrying the cleared marker.
//   Denominator: all non-deleted, non-template Computers (not only servers).
namespace GlpiPlugin\Grcbridge\Aggregate;

final class SacEolPercent
{
    /** Start of the note SAC appends when a signal is cleared (private const in SAC; duplicated here). */
    private const CLEARED_MARKER = 'Signal cleared on ';
    private const ASSESSMENT_REF_PREFIX = 'SAC/eol';

    /**
     * PURE. Compute the aggregate from already-read rows.
     *
     * @param array<int,array<string,mixed>> $findings   Finding rows: id, content, assessment_ref, status
     * @param array<int,array<string,mixed>> $findingItems Finding_Item rows: plugin_riskregister_findings_id, items_id, itemtype
     * @param int                            $totalComputers  countElementsInTable('glpi_computers', ['is_deleted'=>0,'is_template'=>0])
     * @return array{value: float|null, hosts: int, total: int, open_findings: int, message: string}
     *           value is null when total == 0 (do not write).
     */
    public static function calculate(array $findings, array $findingItems, int $totalComputers): array
    {
        // Step 1: open SAC/eol findings (not cleared).
        $openFindingIds = [];
        foreach ($findings as $f) {
            $content = (string) ($f['content'] ?? '');
            if ((string) ($f['is_deleted'] ?? 0) !== '0') {
                continue;
            }
            if (!str_starts_with((string) ($f['assessment_ref'] ?? ''), self::ASSESSMENT_REF_PREFIX)) {
                continue;
            }
            if ((string) ($f['status'] ?? '') === 'Closed') {
                continue;
            }
            if (str_contains($content, self::CLEARED_MARKER)) {
                continue;
            }
            $openFindingIds[(int) $f['id']] = true;
        }

        $openFindings = count($openFindingIds);

        // Step 2: DISTINCT computers linked to those findings.
        $hosts = [];
        if ($openFindingIds !== []) {
            $ids = array_keys($openFindingIds);
            foreach ($findingItems as $fi) {
                if ((string) ($fi['itemtype'] ?? '') !== 'Computer') {
                    continue;
                }
                if (!in_array((int) ($fi['plugin_riskregister_findings_id'] ?? 0), $ids, true)) {
                    continue;
                }
                $hosts[(int) $fi['items_id']] = true;
            }
        }

        $hostCount = count($hosts);

        // Step 3: percentage.
        if ($totalComputers <= 0) {
            return [
                'value'         => null,
                'hosts'         => $hostCount,
                'total'         => $totalComputers,
                'open_findings' => $openFindings,
                'message'       => 'no computers',
            ];
        }

        $value = round(100.0 * $hostCount / $totalComputers, 2);

        return [
            'value'         => $value,
            'hosts'         => $hostCount,
            'total'         => $totalComputers,
            'open_findings' => $openFindings,
            'message'       => sprintf('%d of %d = %.2f%%', $hostCount, $totalComputers, $value),
        ];
    }

    /**
     * Thin reader: queries the database and returns rows for calculate().
     * Staging-tested only; never runs offline.
     *
     * @return array{findings: list<array>, findingItems: list<array>, total_computers: int}
     */
    public static function read(): array
    {
        global $DB;

        $fTable = \GlpiPlugin\Riskregister\Finding::getTable();
        $fiTable = \GlpiPlugin\Riskregister\Finding_Item::getTable();

        $findings = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'content', 'assessment_ref', 'status', 'is_deleted'],
            'FROM'   => $fTable,
            'WHERE'  => [
                'is_deleted'      => 0,
                'assessment_ref'  => ['LIKE', 'SAC/eol%'],
                'status'          => ['<>', 'Closed'],
            ],
        ]) as $row) {
            $findings[] = $row;
        }

        $findingItems = [];
        if ($findings !== []) {
            $ids = array_map(static fn(array $r): int => (int) $r['id'], $findings);
            foreach ($DB->request([
                'SELECT' => ['plugin_riskregister_findings_id', 'items_id', 'itemtype'],
                'FROM'   => $fiTable,
                'WHERE'  => [
                    'plugin_riskregister_findings_id' => $ids,
                    'itemtype'                        => 'Computer',
                ],
            ]) as $row) {
                $findingItems[] = $row;
            }
        }

        $totalComputers = (int) countElementsInTable('glpi_computers', ['is_deleted' => 0, 'is_template' => 0]);

        return [
            'findings'       => $findings,
            'findingItems'   => $findingItems,
            'total_computers' => $totalComputers,
        ];
    }
}
