<?php
// src/Aggregate/CveTicketPlan.php - cve_tickets source (0.1.5): the rules, PURE (no DB, no GLPI), tested offline.
//
// One GLPI ticket per (githubrepos repository, vulnerability): the CVE id, else the GHSA id (ProductSbomPlan's rule).
// Only critical and high Dependabot alerts open a ticket. An Appliance whose grcmanager VEX statement says the
// vulnerability does not affect it (not_affected) or is fixed is left out of the ticket; with no Appliance left there
// is no ticket. An alert GitHub no longer reports gets one followup and is never solved here. An alert that comes back
// after its ticket was solved or closed gets a new ticket, linked to the old one. A ticket closed while the alert is
// still reported is left alone (VEX is the way to say "not affected").
namespace GlpiPlugin\Grcbridge\Aggregate;

final class CveTicketPlan
{
    /** Severities that open a ticket (githubrepos words). */
    public const SEVERITIES = ['critical', 'high'];

    /** At most this many new tickets per run; the rest wait for the next run. */
    public const PER_RUN = 50;

    /** VEX statuses that leave an Appliance out (grcmanager VexRules: CycloneDX resolved -> fixed, false_positive -> not_affected). */
    public const VEX_SKIP = ['not_affected', 'fixed'];

    public const STATE_OPEN = 'open';
    public const STATE_GONE = 'gone';

    public const CREATE = 'create';
    public const KEEP   = 'keep';
    public const BACK   = 'back';
    public const GONE   = 'gone';

    private const RANK = ['critical' => 4, 'high' => 3, 'moderate' => 2, 'low' => 1];

    /**
     * The alerts of one repository, grouped by vulnerability id. Alerts without a usable id are dropped.
     *
     * @param list<array> $alerts githubrepos Api alerts (alert_number, ghsa, cve, severity, cvss, ecosystem, package_name,
     *                            manifest_path, vulnerable_range, patched_version, summary)
     * @return array<string, array{id:string, severity:string, cvss:?float, alerts:list<array>}>
     */
    public static function groups(array $alerts): array
    {
        $out = [];
        foreach ($alerts as $a) {
            if (!is_array($a)) {
                continue;
            }
            $id = ProductSbomPlan::vulnerabilityId($a);
            if ($id === '') {
                continue;
            }
            $sev = strtolower(trim((string) ($a['severity'] ?? '')));
            $cvss = isset($a['cvss']) && is_numeric($a['cvss']) ? (float) $a['cvss'] : null;
            $g = $out[$id] ?? ['id' => $id, 'severity' => '', 'cvss' => null, 'alerts' => []];
            if ((self::RANK[$sev] ?? 0) > (self::RANK[$g['severity']] ?? 0)) {
                $g['severity'] = $sev;
            }
            if ($cvss !== null && ($g['cvss'] === null || $cvss > $g['cvss'])) {
                $g['cvss'] = $cvss;
            }
            $g['alerts'][] = $a;
            $out[$id] = $g;
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    /**
     * The VEX status that applies to one alert package, '' when no statement does. Same choice as grcmanager's
     * VexRules::statementFor(): a statement for a named component beats one for the whole product, a statement for the
     * version beats one for every version, and among equals the latest wins. A component is matched by its purl (with
     * or without version) or by the package name; a component grcbridge cannot match does not apply (so the ticket is
     * made: a missed ticket is worse than an extra one).
     *
     * @param list<array> $statements grcmanager ProductSbom::statements() rows, oldest first
     */
    public static function vexStatus(array $statements, string $vulnId, string $ecosystem, string $package, string $version): string
    {
        $type = ProductSbomPlan::PURL_TYPES[strtoupper(trim($ecosystem))] ?? '';
        $want = $type === '' ? '' : ProductSbomPlan::normalName($type, $type === 'maven' ? str_replace(':', '/', $package) : $package);
        $best = '';
        $bestScore = -1;
        foreach ($statements as $s) {
            if (!is_array($s) || strcasecmp(trim((string) ($s['vulnerability_id'] ?? '')), $vulnId) !== 0) {
                continue;
            }
            $sv = trim((string) ($s['product_version'] ?? ''));
            if ($sv !== '' && $sv !== $version) {
                continue;
            }
            $component = trim((string) ($s['component'] ?? ''));
            if ($component !== '') {
                $p = ProductSbomPlan::parsePurl($component);
                $matches = $p !== null
                    ? $want !== '' && $p['type'] === $type && ProductSbomPlan::normalName($type, $p['name']) === $want
                    : trim($package) !== '' && strcasecmp($component, trim($package)) === 0;
                if (!$matches) {
                    continue;
                }
            }
            $score = ($component !== '' ? 2 : 0) + ($sv !== '' ? 1 : 0);
            if ($score >= $bestScore) {
                $best = strtolower(trim((string) ($s['status'] ?? '')));
                $bestScore = $score;
            }
        }
        return $best;
    }

    /** True when VEX leaves this Appliance out: every alert package of the vulnerability is not_affected or fixed. */
    public static function leftOutByVex(array $group, array $statements, string $version): bool
    {
        if ($group['alerts'] === []) {
            return false;
        }
        foreach ($group['alerts'] as $a) {
            $status = self::vexStatus($statements, $group['id'], (string) ($a['ecosystem'] ?? ''),
                (string) ($a['package_name'] ?? ''), $version);
            if (!in_array($status, self::VEX_SKIP, true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The plan for one repository whose alerts were read.
     *
     * @param list<array>                $alerts     the repository's open alerts (every severity)
     * @param array<int, list<array>>    $statements appliances_id => VEX statements of that Appliance (the Appliances
     *                                               linked to the repository)
     * @param string                     $version    the repository's current release or tag ('' when none)
     * @param array<string, array>       $rows       vulnerability id => tracking row (id, tickets_id, state)
     * @param array<int, bool>           $ticketOpen tickets_id => still open (false or missing: solved, closed, deleted)
     * @return array{actions: list<array>, left_out: int, closed: int}
     */
    public static function plan(array $alerts, array $statements, string $version, array $rows, array $ticketOpen): array
    {
        $groups = self::groups($alerts);
        $actions = [];
        $leftOut = 0;
        $closed = 0;
        $appliances = array_map('intval', array_keys($statements));
        sort($appliances);

        foreach ($groups as $id => $g) {
            if (!in_array($g['severity'], self::SEVERITIES, true)) {
                continue;
            }
            $affected = [];
            foreach ($appliances as $a) {
                if (!self::leftOutByVex($g, $statements[$a] ?? [], $version)) {
                    $affected[] = $a;
                }
            }
            if ($affected === []) {
                $leftOut++;
                continue;
            }
            $row = $rows[$id] ?? null;
            if ($row === null) {
                $actions[] = ['do' => self::CREATE, 'vuln' => $id, 'group' => $g, 'appliances' => $affected, 'row' => 0, 'previous' => 0];
                continue;
            }
            $tid = (int) ($row['tickets_id'] ?? 0);
            $gone = (string) ($row['state'] ?? '') === self::STATE_GONE;
            if ($tid > 0 && !empty($ticketOpen[$tid])) {
                $actions[] = ['do' => $gone ? self::BACK : self::KEEP, 'vuln' => $id, 'group' => $g, 'appliances' => $affected,
                    'row' => (int) $row['id'], 'tickets_id' => $tid];
            } elseif ($gone) {
                // Came back after its ticket was solved or closed: a new ticket, linked to the old one.
                $actions[] = ['do' => self::CREATE, 'vuln' => $id, 'group' => $g, 'appliances' => $affected,
                    'row' => (int) $row['id'], 'previous' => $tid];
            } else {
                // Closed while GitHub still reports it: a person decided; leave it.
                $closed++;
            }
        }

        // Rows GitHub no longer reports at all (any severity): one followup, state gone. Never solved here.
        foreach ($rows as $id => $row) {
            if ((string) ($row['state'] ?? '') !== self::STATE_OPEN || isset($groups[(string) $id])) {
                continue;
            }
            $tid = (int) ($row['tickets_id'] ?? 0);
            $actions[] = ['do' => self::GONE, 'vuln' => (string) $id, 'row' => (int) $row['id'], 'tickets_id' => $tid,
                'followup' => $tid > 0 && !empty($ticketOpen[$tid])];
        }

        return ['actions' => $actions, 'left_out' => $leftOut, 'closed' => $closed];
    }

    /**
     * The creates to do this run: critical before high, then the highest CVSS, then the id; at most $limit.
     *
     * @param list<array> $creates CREATE actions (with 'group')
     * @return list<array>
     */
    public static function firstCreates(array $creates, int $limit = self::PER_RUN): array
    {
        usort($creates, static fn (array $a, array $b): int =>
            [self::RANK[$b['group']['severity']] ?? 0, $b['group']['cvss'] ?? -1.0, $a['repos_id'] ?? 0, $a['vuln']]
            <=> [self::RANK[$a['group']['severity']] ?? 0, $a['group']['cvss'] ?? -1.0, $b['repos_id'] ?? 0, $b['vuln']]);
        return array_slice($creates, 0, max(0, $limit));
    }

    /** GLPI urgency: critical 5 (very high), high 4 (high). */
    public static function urgency(string $severity): int
    {
        return $severity === 'critical' ? 5 : 4;
    }

    /** Ticket externalid: one per repository and vulnerability. */
    public static function externalId(int $reposId, string $vulnId): string
    {
        return mb_substr('grcbridge:cve:' . $reposId . ':' . $vulnId, 0, 255);
    }

    /**
     * Ticket title and HTML body. Every value is escaped; links are built only from validated values.
     *
     * @param array      $group      groups() entry
     * @param array      $repo       githubrepos Api repository() (full_name, html_url)
     * @param list<string> $appliances Appliance names
     * @return array{name:string, content:string}
     */
    public static function text(array $group, array $repo, string $version, array $appliances): array
    {
        $h = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $fullName = (string) ($repo['full_name'] ?? '');
        $name = mb_substr(sprintf('%s (%s) in %s', $group['id'], $group['severity'], $fullName === '' ? 'repository' : $fullName), 0, 255);

        $body = '<p>' . $h(sprintf('GitHub Dependabot reports %s (%s%s) in the repository %s.', $group['id'], $group['severity'],
            $group['cvss'] !== null ? ', CVSS ' . number_format((float) $group['cvss'], 1) : '', $fullName)) . '</p><ul>';
        $body .= '<li><strong>Release or tag:</strong> ' . $h($version === '' ? '-' : $version) . '</li>';
        $body .= '<li><strong>Appliances:</strong> ' . $h(implode(', ', $appliances)) . '</li></ul>';
        $body .= '<p><strong>Alerts</strong></p><ul>';
        foreach ($group['alerts'] as $a) {
            $line = sprintf('%s %s (%s): vulnerable %s; fixed in %s; %s', (string) ($a['ecosystem'] ?? ''), (string) ($a['package_name'] ?? ''),
                (string) ($a['manifest_path'] ?? ''), (string) ($a['vulnerable_range'] ?? '') === '' ? '-' : (string) $a['vulnerable_range'],
                (string) ($a['patched_version'] ?? '') === '' ? '-' : (string) $a['patched_version'], (string) ($a['summary'] ?? ''));
            $url = ProductSbomPlan::alertUrl((string) ($repo['html_url'] ?? ''), (int) ($a['alert_number'] ?? 0));
            $body .= '<li>' . $h($line) . ($url !== '' ? ' <a href="' . $h($url) . '">' . $h('alert #' . (int) $a['alert_number']) . '</a>' : '') . '</li>';
        }
        $body .= '</ul>';
        $ghsa = '';
        foreach ($group['alerts'] as $a) {
            $g = trim((string) ($a['ghsa'] ?? ''));
            if (preg_match('/^GHSA(-[23456789cfghjmpqrvwx]{4}){3}$/i', $g) === 1) {
                $ghsa = 'GHSA' . strtolower(substr($g, 4));
                break;
            }
        }
        if ($ghsa !== '') {
            $adv = 'https://github.com/advisories/' . $ghsa;
            $body .= '<p>Advisory: <a href="' . $h($adv) . '">' . $h($ghsa) . '</a></p>';
        }
        $body .= '<p>' . $h('Created by GRC Bridge from githubrepos. An Appliance is left out when its grcmanager VEX statement says '
            . 'not_affected or fixed. GRC Bridge never solves this ticket: it adds a followup when GitHub no longer reports the alert.') . '</p>';

        return ['name' => $name, 'content' => $body];
    }

    /** Followup text when GitHub no longer reports the alert. */
    public static function goneText(string $vulnId): string
    {
        return '<p>' . htmlspecialchars(sprintf('GitHub no longer reports %s for this repository (last githubrepos read). '
            . 'Check the fix and solve this ticket; GRC Bridge does not solve it.', $vulnId), ENT_QUOTES, 'UTF-8') . '</p>';
    }

    /** Followup text when the alert is reported again while the ticket is still open. */
    public static function backText(string $vulnId): string
    {
        return '<p>' . htmlspecialchars(sprintf('GitHub reports %s for this repository again (last githubrepos read).', $vulnId),
            ENT_QUOTES, 'UTF-8') . '</p>';
    }
}
