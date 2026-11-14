<?php
// src/RiskSync.php
//
// risk_sync: Risk Register (riskregister) -> grcmanager Risk, one way, by field ownership.
//
// riskregister stays the source of truth for the risk itself. The bridge CREATES the grcmanager
// risk through Risk::add() and later UPDATES only the fields it owns (title, description,
// category, probability/impact, residual). Everything grcmanager owns is never sent:
// treatment, justification, acceptance, treatment actions, review date (review_date drives
// grcmanager's reminder mails), and status except "closed" when the source closes.
//
// A hash of the owned fields is kept per link: an admin's edit in grcmanager survives until the
// source risk changes. A risk the admin deletes in grcmanager is not recreated. A source risk
// that is closed or deleted closes the grcmanager risk; nothing is ever deleted there.
//
// Pure core: cellFor(), build(). Reader and runner touch the database; the only class that calls
// grcmanager is Writer.
namespace GlpiPlugin\Grcbridge;

final class RiskSync
{
    public const TABLE = 'glpi_plugin_grcbridge_risklinks';

    /**
     * riskregister 5x5 (likelihood,impact) -> grcmanager 4x4 (probability,impact), chosen so the
     * level grcmanager computes with its default matrix equals the Risk Register level
     * (1-7 Low, 8-11 Medium, 12-15 High, 16-25 Critical), nearest to the proportional cell.
     * The labels are therefore approximate; the true likelihood/impact/score go in the description.
     */
    public const MAP = [
        '1,1' => ['rare', 'low'],       '1,2' => ['rare', 'medium'],     '1,3' => ['rare', 'medium'],
        '1,4' => ['rare', 'high'],      '1,5' => ['rare', 'high'],
        '2,1' => ['possible', 'low'],   '2,2' => ['rare', 'medium'],     '2,3' => ['rare', 'medium'],
        '2,4' => ['possible', 'high'],  '2,5' => ['rare', 'critical'],
        '3,1' => ['possible', 'low'],   '3,2' => ['possible', 'low'],    '3,3' => ['possible', 'medium'],
        '3,4' => ['probable', 'high'],  '3,5' => ['possible', 'critical'],
        '4,1' => ['probable', 'low'],   '4,2' => ['probable', 'medium'], '4,3' => ['probable', 'high'],
        '4,4' => ['probable', 'critical'], '4,5' => ['probable', 'critical'],
        '5,1' => ['probable', 'low'],   '5,2' => ['certain', 'low'],     '5,3' => ['certain', 'medium'],
        '5,4' => ['certain', 'high'],   '5,5' => ['certain', 'critical'],
    ];

    /** PURE. grcmanager [probability, impact] for a 1..5 likelihood/impact, or null when not scored. */
    public static function cellFor(int $likelihood, int $impact): ?array
    {
        return self::MAP[$likelihood . ',' . $impact] ?? null;
    }

    /** PURE. Risk Register level name for a 1..25 score. */
    public static function levelName(int $score): string
    {
        return $score >= 16 ? 'Critical' : ($score >= 12 ? 'High' : ($score >= 8 ? 'Medium' : 'Low'));
    }

    /**
     * PURE. Owned fields and their hash for one source risk row.
     *
     * @param array<string,mixed> $risk  riskregister risk row
     * @param string $category           category name ('' when none)
     * @param string $url                link to the risk in Risk Register ('' when unknown)
     * @return array{fields: array<string,mixed>, hash: string}|null  null when the risk is not scored
     */
    public static function build(array $risk, string $category, string $url): ?array
    {
        $l = (int) ($risk['inherent_likelihood'] ?? 0);
        $i = (int) ($risk['inherent_impact'] ?? 0);
        $cell = self::cellFor($l, $i);
        if ($cell === null) {
            return null;
        }
        $score = $l * $i;
        $id    = (int) $risk['id'];

        $lines = [
            sprintf('Synced from Risk Register #%d. Managed there: these fields are rewritten when the '
                . 'source risk changes. Treatment, justification and acceptance are managed here.', $id),
        ];
        if ($url !== '') {
            $lines[] = 'Source: ' . $url;
        }
        $lines[] = sprintf('Risk Register rating: likelihood %d x impact %d = %d (%s).', $l, $i, $score, self::levelName($score));

        $rl = (int) ($risk['residual_likelihood'] ?? 0);
        $ri = (int) ($risk['residual_impact'] ?? 0);
        $fields = [
            'title'       => sprintf('[RR-%d] %s', $id, trim((string) ($risk['name'] ?? ''))),
            'category'    => 'technical',
            'probability' => $cell[0],
            'impact'      => $cell[1],
        ];
        $rcell = ($rl > 0 && $ri > 0) ? self::cellFor($rl, $ri) : null;
        if ($rcell !== null) {
            $fields['residual_probability'] = $rcell[0];
            $fields['residual_impact']      = $rcell[1];
            $lines[] = sprintf('Residual: likelihood %d x impact %d = %d (%s).', $rl, $ri, $rl * $ri, self::levelName($rl * $ri));
        } else {
            $fields['residual_probability'] = '';
            $fields['residual_impact']      = '';
        }
        if ($category !== '') {
            $lines[] = 'Category: ' . $category;
        }
        foreach (['risk_event' => 'Event', 'risk_cause' => 'Cause', 'impact_description' => 'Impact'] as $col => $label) {
            $text = trim((string) ($risk[$col] ?? ''));
            if ($text !== '') {
                $lines[] = $label . ': ' . $text;
            }
        }
        $fields['description'] = implode("\n", $lines);

        $owner = (int) ($risk['users_id_manager'] ?? 0);
        if ($owner > 0) {
            $fields['users_id'] = $owner;
        }

        ksort($fields);

        return ['fields' => $fields, 'hash' => sha1((string) json_encode($fields))];
    }

    /** True when the source risk no longer counts: deleted, or status Closed. PURE. */
    public static function isClosedAtSource(array $risk): bool
    {
        return (int) ($risk['is_deleted'] ?? 0) === 1 || (string) ($risk['status'] ?? '') === 'Closed';
    }

    /* ------------------------------------------------------------------ */
    /* Reader + runner (database)                                         */
    /* ------------------------------------------------------------------ */

    /**
     * Run one sync. SELECT on riskregister tables; every write to grcmanager goes through Writer.
     *
     * @return array{ok: bool, status: string, value: float|null, message: string}
     */
    public static function run(): array
    {
        global $DB, $CFG_GLPI;

        $categories = [];
        foreach ($DB->request(['SELECT' => ['id', 'completename'], 'FROM' => 'glpi_plugin_riskregister_riskcategories']) as $c) {
            $categories[(int) $c['id']] = (string) $c['completename'];
        }

        $links = [];
        foreach ($DB->request(['FROM' => self::TABLE]) as $l) {
            $links[(int) $l['riskregister_risks_id']] = $l;
        }

        $existing = Writer::existingRiskIds();
        $base = rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/');
        $n = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'closed' => 0, 'skipped' => 0, 'gone' => 0, 'failed' => 0];
        $now = date('Y-m-d H:i:s');

        foreach ($DB->request(['FROM' => 'glpi_plugin_riskregister_risks']) as $risk) {
            $rid  = (int) $risk['id'];
            $link = $links[$rid] ?? null;

            if ($link !== null && $link['state'] !== 'gone' && !isset($existing[(int) $link['grcmanager_risks_id']])) {
                // The admin deleted it in grcmanager: respected, never recreated.
                $DB->update(self::TABLE, ['state' => 'gone', 'last_sync' => $now, 'last_message' => 'deleted in grcmanager'], ['id' => (int) $link['id']]);
                $link['state'] = 'gone';
            }
            if ($link !== null && $link['state'] === 'gone') {
                $n['gone']++;
                continue;
            }

            if (self::isClosedAtSource($risk)) {
                if ($link !== null && $link['state'] !== 'closed') {
                    $res = Writer::closeRisk((int) $link['grcmanager_risks_id']);
                    if ($res === 'closed') {
                        $DB->update(self::TABLE, ['state' => 'closed', 'last_sync' => $now, 'last_message' => 'closed at source'], ['id' => (int) $link['id']]);
                        $n['closed']++;
                    } elseif ($res === 'gone') {
                        $DB->update(self::TABLE, ['state' => 'gone', 'last_sync' => $now, 'last_message' => 'deleted in grcmanager'], ['id' => (int) $link['id']]);
                        $n['gone']++;
                    } else {
                        $DB->update(self::TABLE, ['last_sync' => $now, 'last_message' => 'close refused by grcmanager (' . $res . ')'], ['id' => (int) $link['id']]);
                        $n['failed']++;
                    }
                }
                continue;
            }

            $url = $base !== '' ? $base . '/plugins/riskregister/front/risk.form.php?id=' . $rid : '';
            $built = self::build($risk, $categories[(int) ($risk['plugin_riskregister_riskcategories_id'] ?? 0)] ?? '', $url);
            if ($built === null) {
                $n['skipped']++;
                continue;
            }

            if ($link === null) {
                $gid = Writer::createRisk($built['fields']);
                if ($gid === false) {
                    $n['failed']++;
                    continue;
                }
                $DB->insert(self::TABLE, [
                    'riskregister_risks_id' => $rid, 'grcmanager_risks_id' => $gid, 'source_hash' => $built['hash'],
                    'state' => 'active', 'last_sync' => $now, 'last_message' => 'created',
                ]);
                $n['created']++;
                continue;
            }

            $reopen = $link['state'] === 'closed';
            if (!$reopen && $link['source_hash'] === $built['hash']) {
                $n['unchanged']++;
                continue;
            }

            $res = Writer::updateRisk((int) $link['grcmanager_risks_id'], $built['fields'], $reopen);
            if ($res === 'ok') {
                $DB->update(self::TABLE, [
                    'source_hash' => $built['hash'], 'state' => 'active', 'last_sync' => $now,
                    'last_message' => $reopen ? 'reopened' : 'updated',
                ], ['id' => (int) $link['id']]);
                $n['updated']++;
            } elseif ($res === 'gone') {
                $DB->update(self::TABLE, ['state' => 'gone', 'last_sync' => $now, 'last_message' => 'deleted in grcmanager'], ['id' => (int) $link['id']]);
                $n['gone']++;
            } else {
                $n['failed']++;
            }
        }

        $total = (int) countElementsInTable(self::TABLE, ['state' => 'active']);
        $msg = sprintf(
            'created %d, updated %d, unchanged %d, closed %d, not scored %d, deleted in grcmanager %d, failed %d',
            $n['created'], $n['updated'], $n['unchanged'], $n['closed'], $n['skipped'], $n['gone'], $n['failed']
        );

        return ['ok' => $n['failed'] === 0, 'status' => $n['failed'] === 0 ? 'ok' : 'error', 'value' => (float) $total, 'message' => $msg];
    }
}
