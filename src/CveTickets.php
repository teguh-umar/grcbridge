<?php
// src/CveTickets.php - cve_tickets source (0.1.5): GLPI tickets for the critical and high Dependabot alerts of the GitHub
// repositories linked to Appliances. The rules are in Aggregate\CveTicketPlan (pure, tested offline).
//
// Reads githubrepos only through its public Api (links, repository, supplyChain) and grcmanager's VEX statements through
// ProductSbom::statements() (GrcContract). Writes only GLPI core objects through their classes (Ticket, Item_Ticket,
// Ticket_Ticket, ITILFollowup) and its own table glpi_plugin_grcbridge_cvetickets. Nothing is written to githubrepos or
// grcmanager. A repository whose alerts could not be read is left alone (no ticket, no followup).
namespace GlpiPlugin\Grcbridge;

use GlpiPlugin\Grcbridge\Aggregate\CveTicketPlan;

final class CveTickets
{
    public const TABLE = 'glpi_plugin_grcbridge_cvetickets';
    public const CATEGORY_KEY = 'cve_tickets_itilcategories_id';
    public const GROUP_KEY = 'cve_tickets_groups_id';

    /** @return array{itilcategories_id:int, groups_id:int} */
    public static function settings(): array
    {
        $v = \Config::getConfigurationValues(CodeRepository::CONFIG_CONTEXT, [self::CATEGORY_KEY, self::GROUP_KEY]);
        return ['itilcategories_id' => max(0, (int) ($v[self::CATEGORY_KEY] ?? 0)), 'groups_id' => max(0, (int) ($v[self::GROUP_KEY] ?? 0))];
    }

    /** Store the two settings; each must name an existing category / group (0 clears it). Returns '' or the reason. */
    public static function saveSettings(int $categoryId, int $groupId): string
    {
        if ($categoryId > 0 && !(new \ITILCategory())->getFromDB($categoryId)) {
            return 'that ticket category does not exist';
        }
        if ($groupId > 0) {
            $group = new \Group();
            if (!$group->getFromDB($groupId)) {
                return 'that group does not exist';
            }
            if ((int) ($group->fields['is_requester'] ?? 1) !== 1) {
                return 'that group cannot be a requester';
            }
        }
        \Config::setConfigurationValues(CodeRepository::CONFIG_CONTEXT, [
            self::CATEGORY_KEY => (string) max(0, $categoryId),
            self::GROUP_KEY    => (string) max(0, $groupId),
        ]);
        return '';
    }

    /**
     * @return array{ok: bool, status: string, value: float|null, message: string}
     */
    public static function run(): array
    {
        global $DB;

        $skip = static fn (string $why): array => ['ok' => false, 'status' => 'skipped', 'value' => null, 'message' => $why];
        $error = static fn (string $why): array => ['ok' => false, 'status' => 'error', 'value' => null, 'message' => mb_substr($why, 0, 255)];

        $set = self::settings();
        if ($set['itilcategories_id'] <= 0 || $set['groups_id'] <= 0) {
            return $skip('set the ticket category and the requester group first; no ticket made');
        }
        if (!(new \ITILCategory())->getFromDB($set['itilcategories_id']) || !(new \Group())->getFromDB($set['groups_id'])) {
            return $error('the ticket category or the requester group no longer exists; no ticket made');
        }

        $answer = GithubSource::links();
        if (empty($answer['ok'])) {
            return $error('githubrepos links could not be read (' . (string) ($answer['error'] ?? '') . '); nothing done');
        }
        $byRepo = [];
        foreach ((array) ($answer['links'] ?? []) as $l) {
            $byRepo[(int) $l['repos_id']][(int) $l['appliances_id']] = true;
        }
        if ($byRepo === []) {
            return $skip('no Appliance has a GitHub repository link in githubrepos; nothing done');
        }
        $applianceIds = [];
        foreach ($byRepo as $ids) {
            $applianceIds += $ids;
        }
        $names = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'name'],
            'FROM'   => \Appliance::getTable(),
            'WHERE'  => ['id' => array_keys($applianceIds), 'is_deleted' => 0, 'is_template' => 0],
        ]) as $row) {
            $names[(int) $row['id']] = (string) $row['name'];
        }

        $counts = ['created' => 0, 'kept' => 0, 'back' => 0, 'gone' => 0, 'left_out' => 0, 'closed' => 0, 'not_read' => 0, 'waiting' => 0];
        $errors = [];
        $creates = [];
        foreach ($byRepo as $reposId => $ids) {
            $ids = array_values(array_filter(array_keys($ids), static fn (int $a): bool => isset($names[$a])));
            if ($ids === []) {
                continue;
            }
            $repo = GithubSource::repository($reposId);
            if ($repo === null) {
                $errors[] = sprintf('repository #%d: githubrepos has no such repository', $reposId);
                continue;
            }
            $supply = GithubSource::supplyChain($reposId);
            if (empty($supply['ok'])) {
                $errors[] = sprintf('repository #%d: supply chain could not be read (%s)', $reposId, (string) ($supply['error'] ?? ''));
                continue;
            }
            if (empty($supply['found']) || (string) ($supply['alerts_status'] ?? '') !== 'ok') {
                $counts['not_read']++;
                continue;
            }
            $version = mb_substr(trim((string) ($repo['version_name'] ?? '')), 0, 100);
            $statements = [];
            try {
                foreach ($ids as $a) {
                    $statements[$a] = \GlpiPlugin\Grcmanager\ProductSbom::statements($a);
                }
            } catch (\Throwable $e) {
                $errors[] = sprintf('repository #%d: grcmanager VEX statements could not be read (%s)', $reposId, (new \ReflectionClass($e))->getShortName());
                continue;
            }
            $rows = self::rows($reposId);
            $plan = CveTicketPlan::plan((array) ($supply['alerts'] ?? []), $statements, $version, $rows, self::openTickets($rows));
            $counts['left_out'] += $plan['left_out'];
            $counts['closed'] += $plan['closed'];
            foreach ($plan['actions'] as $act) {
                $act['repos_id'] = $reposId;
                $act['repo'] = $repo;
                $act['version'] = $version;
                $act['names'] = $names;
                if ($act['do'] === CveTicketPlan::CREATE) {
                    $creates[] = $act;
                    continue;
                }
                $e = self::apply($act);
                if ($e !== '') {
                    $errors[] = $e;
                } else {
                    $counts[$act['do'] === CveTicketPlan::KEEP ? 'kept' : $act['do']]++;
                }
            }
        }

        $first = CveTicketPlan::firstCreates($creates);
        $counts['waiting'] = count($creates) - count($first);
        foreach ($first as $act) {
            $e = self::create($act, $set);
            if ($e !== '') {
                $errors[] = $e;
            } else {
                $counts['created']++;
            }
        }

        $message = sprintf('created %d; open %d; reported again %d; no longer reported %d; left out by VEX %d; closed and still reported %d; alerts not read %d',
            $counts['created'], $counts['kept'], $counts['back'], $counts['gone'], $counts['left_out'], $counts['closed'], $counts['not_read']);
        if ($counts['waiting'] > 0) {
            $message .= sprintf('; %d more wait for the next run (at most %d new tickets per run)', $counts['waiting'], CveTicketPlan::PER_RUN);
        }
        if ($errors !== []) {
            $message .= '; errors: ' . implode('; ', array_slice($errors, 0, 3));
        }

        return ['ok' => $errors === [], 'status' => $errors === [] ? 'ok' : 'error', 'value' => (float) $counts['created'],
            'message' => mb_substr($message, 0, 255)];
    }

    /** KEEP, BACK and GONE. Returns '' or the reason. */
    private static function apply(array $act): string
    {
        global $DB;
        $now = date('Y-m-d H:i:s');
        $label = sprintf('repository #%d %s', $act['repos_id'], $act['vuln']);

        if ($act['do'] === CveTicketPlan::GONE) {
            if ($act['followup'] && !self::followup($act['tickets_id'], CveTicketPlan::goneText($act['vuln']))) {
                return $label . ': GLPI did not add the followup';
            }
            $DB->update(self::TABLE, ['state' => CveTicketPlan::STATE_GONE, 'gone_at' => $now], ['id' => $act['row']]);
            return '';
        }

        self::linkAppliances($act['tickets_id'], $act['appliances']);
        if ($act['do'] === CveTicketPlan::BACK && !self::followup($act['tickets_id'], CveTicketPlan::backText($act['vuln']))) {
            return $label . ': GLPI did not add the followup';
        }
        $DB->update(self::TABLE, ['state' => CveTicketPlan::STATE_OPEN, 'severity' => $act['group']['severity'], 'last_seen' => $now,
            'gone_at' => null], ['id' => $act['row']]);
        return '';
    }

    /** CREATE: the ticket, its Appliances, the link to the earlier ticket, the row. Returns '' or the reason. */
    private static function create(array $act, array $set): string
    {
        global $DB;
        $now = date('Y-m-d H:i:s');
        $g = $act['group'];
        $names = array_map(static fn (int $a): string => (string) ($act['names'][$a] ?? ('#' . $a)), $act['appliances']);
        $text = CveTicketPlan::text($g, $act['repo'], $act['version'], $names);

        $ticket = new \Ticket();
        $id = (int) $ticket->add([
            'name'                 => $text['name'],
            'content'              => $text['content'],
            'type'                 => \Ticket::INCIDENT_TYPE,
            'entities_id'          => (int) ($act['repo']['entities_id'] ?? 0),
            'itilcategories_id'    => $set['itilcategories_id'],
            'urgency'              => CveTicketPlan::urgency($g['severity']),
            '_groups_id_requester' => [$set['groups_id']],
            'externalid'           => CveTicketPlan::externalId($act['repos_id'], $act['vuln']),
        ]);
        if ($id <= 0) {
            return sprintf('repository #%d %s: GLPI did not create the ticket', $act['repos_id'], $act['vuln']);
        }
        self::linkAppliances($id, $act['appliances']);
        $previous = (int) $act['previous'];
        if ($previous > 0 && (new \Ticket())->getFromDB($previous)) {
            (new \Ticket_Ticket())->add(['tickets_id_1' => $id, 'tickets_id_2' => $previous, 'link' => \Ticket_Ticket::LINK_TO]);
        }

        $row = ['tickets_id' => $id, 'severity' => $g['severity'], 'state' => CveTicketPlan::STATE_OPEN, 'last_seen' => $now, 'gone_at' => null];
        if ((int) $act['row'] > 0) {
            $DB->update(self::TABLE, $row, ['id' => (int) $act['row']]);
        } else {
            $DB->insert(self::TABLE, $row + ['repos_id' => $act['repos_id'], 'vulnerability_id' => $act['vuln'], 'first_seen' => $now]);
        }
        return '';
    }

    /** Link the Appliances not linked yet. */
    private static function linkAppliances(int $ticketsId, array $appliances): void
    {
        global $DB;
        $have = [];
        foreach ($DB->request([
            'SELECT' => ['items_id'],
            'FROM'   => \Item_Ticket::getTable(),
            'WHERE'  => ['tickets_id' => $ticketsId, 'itemtype' => 'Appliance'],
        ]) as $r) {
            $have[(int) $r['items_id']] = true;
        }
        foreach ($appliances as $a) {
            if (!isset($have[$a])) {
                (new \Item_Ticket())->add(['tickets_id' => $ticketsId, 'itemtype' => 'Appliance', 'items_id' => $a]);
            }
        }
    }

    private static function followup(int $ticketsId, string $content): bool
    {
        return (int) (new \ITILFollowup())->add(['itemtype' => 'Ticket', 'items_id' => $ticketsId, 'content' => $content, 'is_private' => 0]) > 0;
    }

    /** @return array<string, array> vulnerability id => row */
    private static function rows(int $reposId): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['repos_id' => $reposId]]) as $r) {
            $out[(string) $r['vulnerability_id']] = $r;
        }
        return $out;
    }

    /**
     * Which of the rows' tickets are still open: not deleted, and not solved or closed.
     *
     * @return array<int, bool>
     */
    private static function openTickets(array $rows): array
    {
        global $DB;
        $ids = array_values(array_filter(array_map(static fn (array $r): int => (int) $r['tickets_id'], $rows)));
        if ($ids === []) {
            return [];
        }
        $done = array_merge(\Ticket::getSolvedStatusArray(), \Ticket::getClosedStatusArray());
        $out = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'status', 'is_deleted'],
            'FROM'   => \Ticket::getTable(),
            'WHERE'  => ['id' => $ids],
        ]) as $t) {
            $out[(int) $t['id']] = (int) $t['is_deleted'] === 0 && !in_array((int) $t['status'], $done, true);
        }
        return $out;
    }

    /**
     * The tracked rows with their ticket status, for the settings page (database only).
     *
     * @return list<array>
     */
    public static function tracked(int $limit = 100): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request([
            'SELECT'    => ['c.repos_id', 'c.vulnerability_id', 'c.tickets_id', 'c.severity', 'c.state', 'c.last_seen', 't.status', 't.is_deleted'],
            'FROM'      => self::TABLE . ' AS c',
            'LEFT JOIN' => [\Ticket::getTable() . ' AS t' => ['ON' => ['c' => 'tickets_id', 't' => 'id']]],
            'ORDER'     => ['c.last_seen DESC', 'c.id DESC'],
            'LIMIT'     => $limit,
        ]) as $r) {
            $out[] = $r;
        }
        return $out;
    }
}
