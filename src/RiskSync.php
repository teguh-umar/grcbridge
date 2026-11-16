<?php
// src/RiskSync.php
//
// risk_sync: Risk Register (riskregister) <-> grcmanager Risk, a real two-way sync.
//
// Same risk, same source: a change on either side reaches the other.
//   Two-way fields (lossless mapping): title, treatment, status (open / in treatment / closed),
//   owner. Per field the sync compares both sides with the value it last synced (the base):
//   only one side changed = that side wins; both changed = the side whose risk row was modified
//   later wins (tie = riskregister). A value one side cannot express (riskregister "Treated",
//   grcmanager "accepted") is left alone.
//   One-way fields riskregister -> grcmanager: description, category, rating and residual. The
//   5x5 and 4x4 scales cannot be mapped back, and grcmanager's own justification, acceptance and
//   treatment actions are never touched.
// Never sent: review_date (it drives reminder mails on both sides). Nothing is ever deleted: a
// source risk that is soft-deleted closes the grcmanager one; a risk the admin purges in
// grcmanager is recorded as `gone` and not recreated.
//
// Pure core: cellFor(), build(), canonR(), canonG(), plan(). The runner touches the database.
// grcmanager is written only through Writer, riskregister only through RegisterWriter, both with
// the plugins' own add()/update() (no raw SQL).
namespace GlpiPlugin\Grcbridge;

final class RiskSync
{
    public const TABLE = 'glpi_plugin_grcbridge_risklinks';

    /** Fields synced both ways, in canonical form. */
    public const TWO_WAY = ['title', 'treatment', 'status', 'owner'];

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

    private const STATUS_R  = ['Open' => 'open', 'In Treatment' => 'in_treatment', 'Closed' => 'closed'];
    private const STATUS_G  = ['identified' => 'open', 'in_treatment' => 'in_treatment', 'closed' => 'closed'];
    private const TREATMENT = ['Mitigate' => 'mitigate', 'Transfer' => 'transfer', 'Avoid' => 'avoid', 'Accept' => 'accept'];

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
     * PURE. The one-way fields (description, category, rating, residual) and their hash.
     *
     * @param array<string,mixed> $risk  riskregister risk row
     * @param string $category           category name ('' when none)
     * @param string $url                link to the risk in Risk Register ('' when unknown)
     * @return array{fields: array<string,mixed>, hash: string}|null  null when the risk is not scored
     */
    public static function build(array $risk, string $category, string $url, bool $withEntity = false): ?array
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
            sprintf('Synced from Risk Register #%d. Description, category and rating come from there and are '
                . 'rewritten when the source changes. Title, treatment, status and owner are kept in step '
                . 'both ways; justification and acceptance are managed here.', $id),
        ];
        if ($url !== '') {
            $lines[] = 'Source: ' . $url;
        }
        $lines[] = sprintf('Risk Register rating: likelihood %d x impact %d = %d (%s).', $l, $i, $score, self::levelName($score));

        $rl = (int) ($risk['residual_likelihood'] ?? 0);
        $ri = (int) ($risk['residual_impact'] ?? 0);
        $fields = [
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

        // grcmanager 2.53+ gives a risk an entity. It follows the source risk (one way), so where the
        // grcmanager risk lands never depends on who runs the sync (cron: root, Run now: the admin's active entity).
        if ($withEntity) {
            $fields['entities_id']  = (int) ($risk['entities_id'] ?? 0);
            $fields['is_recursive'] = (int) !empty($risk['is_recursive']);
        }

        ksort($fields);

        return ['fields' => $fields, 'hash' => sha1((string) json_encode($fields))];
    }

    /* ------------------------------------------------------------------ */
    /* Two-way fields: canonical form, mapping, plan (all PURE)           */
    /* ------------------------------------------------------------------ */

    /** @return array{title: ?string, treatment: ?string, status: ?string, owner: ?int} riskregister side */
    public static function canonR(array $risk): array
    {
        $t = (string) ($risk['treatment_option'] ?? '');

        return [
            'title'     => trim((string) ($risk['name'] ?? '')),
            'treatment' => $t === '' ? '' : (self::TREATMENT[$t] ?? null),
            'status'    => self::STATUS_R[(string) ($risk['status'] ?? '')] ?? null,   // "Treated" has no counterpart
            'owner'     => (int) ($risk['users_id_manager'] ?? 0),
        ];
    }

    /** @return array{title: ?string, treatment: ?string, status: ?string, owner: ?int} grcmanager side */
    public static function canonG(array $row, int $riskregisterId): array
    {
        $title  = trim((string) ($row['title'] ?? ''));
        $prefix = sprintf('[RR-%d] ', $riskregisterId);
        if (str_starts_with($title, $prefix)) {
            $title = trim(substr($title, strlen($prefix)));
        }
        $t = (string) ($row['treatment'] ?? '');

        return [
            'title'     => $title,
            'treatment' => $t === '' ? '' : (in_array($t, self::TREATMENT, true) ? $t : null),
            'status'    => self::STATUS_G[(string) ($row['status'] ?? '')] ?? null,    // "accepted" has no counterpart
            'owner'     => (int) ($row['users_id'] ?? 0),
        ];
    }

    /** Native riskregister column => value for canonical two-way values. */
    public static function nativeR(array $canon): array
    {
        $out = [];
        foreach ($canon as $f => $v) {
            if ($f === 'title') {
                $out['name'] = (string) $v;
            } elseif ($f === 'treatment') {
                $out['treatment_option'] = $v === '' ? '' : (array_flip(self::TREATMENT)[$v] ?? '');
            } elseif ($f === 'status') {
                $out['status'] = array_flip(self::STATUS_R)[$v] ?? 'Open';
            } elseif ($f === 'owner') {
                $out['users_id_manager'] = (int) $v;
            }
        }

        return $out;
    }

    /** Native grcmanager column => value for canonical two-way values. */
    public static function nativeG(array $canon, int $riskregisterId): array
    {
        $out = [];
        foreach ($canon as $f => $v) {
            if ($f === 'title') {
                $out['title'] = sprintf('[RR-%d] %s', $riskregisterId, (string) $v);
            } elseif ($f === 'treatment') {
                $out['treatment'] = (string) $v;
            } elseif ($f === 'status') {
                $out['status'] = array_flip(self::STATUS_G)[$v] ?? 'identified';
            } elseif ($f === 'owner') {
                $out['users_id'] = (int) $v;
            }
        }

        return $out;
    }

    /**
     * PURE. Three-way compare of the two-way fields.
     *
     * @param array<string,mixed> $base last synced canonical values (empty when unknown)
     * @param array<string,mixed> $r    current riskregister canonical values
     * @param array<string,mixed> $g    current grcmanager canonical values
     * @param string $modR  riskregister row date_mod, $modG grcmanager row date_mod ('Y-m-d H:i:s')
     * @return array{toR: array, toG: array, base: array, conflicts: list<string>}
     *   toR / toG: canonical values to write on that side; base: the fields already settled
     */
    public static function plan(array $base, array $r, array $g, string $modR, string $modG): array
    {
        $toR = [];
        $toG = [];
        $conflicts = [];
        $newBase = $base;
        foreach (self::TWO_WAY as $f) {
            $cr = $r[$f] ?? null;
            $cg = $g[$f] ?? null;
            if ($cr === null || $cg === null) {
                continue;                       // one side cannot express this value: leave it
            }
            if ($cr === $cg) {
                $newBase[$f] = $cr;
                continue;
            }
            $known = array_key_exists($f, $base);
            $chR   = !$known || $cr !== $base[$f];
            $chG   = !$known || $cg !== $base[$f];
            if ($chR && !$chG) {
                $toG[$f] = $cr;
            } elseif ($chG && !$chR) {
                $toR[$f] = $cg;
            } else {
                // Both changed (or no base to tell): the later modified row wins, a tie goes to riskregister.
                if (strcmp($modG, $modR) > 0) {
                    $toR[$f] = $cg;
                } else {
                    $toG[$f] = $cr;
                }
                $conflicts[] = $f;
            }
        }

        return ['toR' => $toR, 'toG' => $toG, 'base' => $newBase, 'conflicts' => $conflicts];
    }

    /** True when the source risk was soft-deleted. PURE. */
    public static function isDeletedAtSource(array $risk): bool
    {
        return (int) ($risk['is_deleted'] ?? 0) === 1;
    }

    /* ------------------------------------------------------------------ */
    /* Runner (database)                                                  */
    /* ------------------------------------------------------------------ */

    /**
     * Run one sync. SELECT on both plugins' tables; every write goes through Writer
     * (grcmanager) or RegisterWriter (riskregister).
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
        $grc  = Writer::riskRows();
        $withEntity = $DB->fieldExists('glpi_plugin_grcmanager_risks', 'entities_id');
        $base = rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/');
        $n    = ['created' => 0, 'to_grc' => 0, 'to_rr' => 0, 'conflicts' => 0, 'unchanged' => 0,
                 'closed' => 0, 'skipped' => 0, 'gone' => 0, 'failed' => 0];
        $now  = date('Y-m-d H:i:s');

        foreach ($DB->request(['FROM' => 'glpi_plugin_riskregister_risks']) as $risk) {
            $rid  = (int) $risk['id'];
            $link = $links[$rid] ?? null;

            if ($link !== null && $link['state'] !== 'gone' && !isset($grc[(int) $link['grcmanager_risks_id']])) {
                // The admin deleted it in grcmanager: respected, never recreated.
                $DB->update(self::TABLE, ['state' => 'gone', 'last_sync' => $now, 'last_message' => 'deleted in grcmanager'], ['id' => (int) $link['id']]);
                $link['state'] = 'gone';
            }
            if ($link !== null && $link['state'] === 'gone') {
                $n['gone']++;
                continue;
            }

            // Soft-deleted at source: close the grcmanager risk, never delete it.
            if (self::isDeletedAtSource($risk)) {
                if ($link !== null && $link['state'] !== 'closed') {
                    $res = Writer::closeRisk((int) $link['grcmanager_risks_id']);
                    $DB->update(self::TABLE, [
                        'state'        => $res === 'closed' ? 'closed' : $link['state'],
                        'last_sync'    => $now,
                        'last_message' => $res === 'closed' ? 'deleted at source, closed' : 'close refused by grcmanager',
                    ], ['id' => (int) $link['id']]);
                    if ($res === 'closed') {
                        $n['closed']++;
                    } else {
                        $n['failed']++;
                    }
                }
                continue;
            }

            $url   = $base !== '' ? $base . '/plugins/riskregister/front/risk.form.php?id=' . $rid : '';
            $built = self::build($risk, $categories[(int) ($risk['plugin_riskregister_riskcategories_id'] ?? 0)] ?? '', $url, $withEntity);
            if ($built === null) {
                $n['skipped']++;
                continue;
            }
            $cr = self::canonR($risk);

            // ---- create ----
            if ($link === null) {
                if ($cr['status'] === 'closed') {
                    continue;                   // never create a risk that is already closed
                }
                $canon  = array_filter($cr, static fn($v) => $v !== null);
                $create = $built['fields'] + self::nativeG($canon, $rid);
                $gid    = Writer::createRisk($create);
                if ($gid === false) {
                    $n['failed']++;
                    continue;
                }
                $DB->insert(self::TABLE, [
                    'riskregister_risks_id' => $rid, 'grcmanager_risks_id' => $gid, 'source_hash' => $built['hash'],
                    'base_json' => json_encode($canon), 'state' => 'active', 'last_sync' => $now, 'last_message' => 'created',
                ]);
                $n['created']++;
                continue;
            }

            // ---- two-way compare ----
            $g       = $grc[(int) $link['grcmanager_risks_id']];
            $baseVal = json_decode((string) ($link['base_json'] ?? ''), true);
            $baseVal = is_array($baseVal) ? $baseVal : [];
            $plan    = self::plan(
                $baseVal, $cr, self::canonG($g, $rid),
                (string) ($risk['date_mod'] ?? ''), (string) ($g['date_mod'] ?? '')
            );
            $reopen = $link['state'] === 'closed';
            if ($reopen) {
                unset($plan['toR']['status']);
                $plan['toG']['status'] = $cr['status'] ?? 'open';
            }
            $oneWay = $link['source_hash'] !== $built['hash'];

            if (!$oneWay && $plan['toR'] === [] && $plan['toG'] === []) {
                if ($plan['base'] !== $baseVal) {
                    $DB->update(self::TABLE, ['base_json' => json_encode($plan['base'])], ['id' => (int) $link['id']]);
                }
                $n['unchanged']++;
                continue;
            }

            $newBase = $plan['base'];
            $hash    = $link['source_hash'];
            $failed  = false;
            $msg     = [];

            // grcmanager: one-way fields + two-way values headed there; status goes last because
            // grcmanager may refuse to close a risk that needs a treatment action.
            if ($oneWay || $plan['toG'] !== []) {
                $gv     = $plan['toG'];
                $status = $gv['status'] ?? null;
                unset($gv['status']);
                $fields = ($oneWay ? $built['fields'] : []) + self::nativeG($gv, $rid);
                $res    = $fields === [] ? 'ok' : Writer::updateRisk((int) $link['grcmanager_risks_id'], $fields);
                if ($res === 'gone') {
                    $DB->update(self::TABLE, ['state' => 'gone', 'last_sync' => $now, 'last_message' => 'deleted in grcmanager'], ['id' => (int) $link['id']]);
                    $n['gone']++;
                    continue;
                }
                if ($res === 'ok') {
                    foreach ($gv as $f => $v) {
                        $newBase[$f] = $v;
                    }
                    if ($oneWay) {
                        $hash = $built['hash'];
                    }
                } else {
                    $failed = true;
                    $msg[]  = 'grcmanager refused the update';
                }
                if ($status !== null) {
                    if (Writer::updateRisk((int) $link['grcmanager_risks_id'], self::nativeG(['status' => $status], $rid)) === 'ok') {
                        $newBase['status'] = $status;
                    } else {
                        $failed = true;
                        $msg[]  = 'status refused by grcmanager (retried next run)';
                    }
                }
                $n['to_grc']++;
                $msg[] = 'to grcmanager: ' . implode(',', array_merge($oneWay ? ['rating/description'] : [], array_keys($plan['toG'])));
            }

            // riskregister: two-way values headed there.
            if ($plan['toR'] !== []) {
                if (RegisterWriter::updateRisk($rid, self::nativeR($plan['toR']))) {
                    foreach ($plan['toR'] as $f => $v) {
                        $newBase[$f] = $v;
                    }
                    $n['to_rr']++;
                    $msg[] = 'to riskregister: ' . implode(',', array_keys($plan['toR']));
                } else {
                    $failed = true;
                    $msg[]  = 'riskregister refused the update';
                }
            }
            if ($plan['conflicts'] !== []) {
                $n['conflicts']++;
                $msg[] = 'both changed (' . implode(',', $plan['conflicts']) . '): later edit wins';
            }
            if ($failed) {
                $n['failed']++;
            }

            $DB->update(self::TABLE, [
                'source_hash'  => $hash,
                'base_json'    => json_encode($newBase),
                'state'        => ($failed && $reopen) ? 'closed' : 'active',
                'last_sync'    => $now,
                'last_message' => substr(implode('; ', $msg), 0, 250),
            ], ['id' => (int) $link['id']]);
        }

        $total  = (int) countElementsInTable(self::TABLE, ['state' => 'active']);
        $msgOut = sprintf(
            'created %d, to grcmanager %d, to riskregister %d, conflicts %d, unchanged %d, closed %d, '
            . 'not scored %d, deleted in grcmanager %d, failed %d',
            $n['created'], $n['to_grc'], $n['to_rr'], $n['conflicts'], $n['unchanged'], $n['closed'],
            $n['skipped'], $n['gone'], $n['failed']
        );

        return ['ok' => $n['failed'] === 0, 'status' => $n['failed'] === 0 ? 'ok' : 'error', 'value' => (float) $total, 'message' => $msgOut];
    }
}
