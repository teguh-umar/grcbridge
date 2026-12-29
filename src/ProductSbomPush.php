<?php
// src/ProductSbomPush.php - product_sbom source (0.1.0-rc31): for every Appliance linked to a GitHub repository with a
// release or tag (0.1.4-rc2), imports one CycloneDX SBOM (components + open Dependabot alerts) into grcmanager's Product SBOM tab.
// Reads githubrepos (SupplyChain::links()/forRepo(), its _repos rows); writes grcmanager ONLY through its own
// ProductSbom::importSbom() and deleteSbom(), and its own table glpi_plugin_grcbridge_sbompushes. The rules are in
// Aggregate\ProductSbomPlan (pure, tested offline). Design: githubrepos docs/superpowers/specs/2026-12-16-sbom-sca-design.md.
namespace GlpiPlugin\Grcbridge;

use GlpiPlugin\Grcbridge\Aggregate\ProductSbomPlan;

final class ProductSbomPush
{
    public const TABLE = 'glpi_plugin_grcbridge_sbompushes';

    /**
     * The links with their repository row and the last push for the repository's current version. No document is
     * built here (the settings page uses it).
     *
     * With the githubrepos Api (0.1.4) a links() read the Api could not do throws: the cron run and the page
     * report it, and nothing is imported or forgotten.
     *
     * @return list<array{appliances_id:int, appliance:string, repos_id:int, repo:array, last:?array}>
     */
    public static function links(): array
    {
        global $DB;

        if (GithubSource::apiRevision() >= 1) {
            return self::linksFromApi();
        }

        $links = \GlpiPlugin\Githubrepos\SupplyChain::links();
        if ($links === []) {
            return [];
        }
        $repoIds = array_values(array_unique(array_map(static fn (array $l): int => (int) $l['repos_id'], $links)));
        $repos = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'full_name', 'html_url', 'version_name', 'version_kind'],
            'FROM'   => \GlpiPlugin\Githubrepos\Repo::getTable(),
            'WHERE'  => ['id' => $repoIds],
        ]) as $row) {
            $repos[(int) $row['id']] = $row;
        }
        $applianceIds = array_values(array_unique(array_map(static fn (array $l): int => (int) $l['appliances_id'], $links)));
        $names = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'name'],
            'FROM'   => \Appliance::getTable(),
            'WHERE'  => ['id' => $applianceIds, 'is_deleted' => 0],
        ]) as $row) {
            $names[(int) $row['id']] = (string) $row['name'];
        }

        $out = [];
        foreach ($links as $l) {
            $a = (int) $l['appliances_id'];
            $r = (int) $l['repos_id'];
            if (!isset($repos[$r], $names[$a])) {
                continue;
            }
            $version = mb_substr(trim((string) ($repos[$r]['version_name'] ?? '')), 0, 100);
            $out[] = ['appliances_id' => $a, 'appliance' => $names[$a], 'repos_id' => $r, 'repo' => $repos[$r],
                'last' => $version === '' ? null : self::lastPush($a, $r, $version)];
        }
        return $out;
    }

    /** 0.1.4: the links and repositories through the githubrepos Api only (links(), repository()). */
    private static function linksFromApi(): array
    {
        global $DB;

        $answer = GithubSource::links();
        if (empty($answer['ok'])) {
            throw new \RuntimeException('githubrepos links could not be read (' . (string) ($answer['error'] ?? '') . ')');
        }
        $links = (array) ($answer['links'] ?? []);
        if ($links === []) {
            return [];
        }
        $repos = [];
        foreach (array_values(array_unique(array_map(static fn (array $l): int => (int) $l['repos_id'], $links))) as $id) {
            $repo = GithubSource::repository($id);
            if ($repo !== null) {
                $repos[$id] = $repo;
            }
        }
        $applianceIds = array_values(array_unique(array_map(static fn (array $l): int => (int) $l['appliances_id'], $links)));
        $names = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'name'],
            'FROM'   => \Appliance::getTable(),
            'WHERE'  => ['id' => $applianceIds, 'is_deleted' => 0],
        ]) as $row) {
            $names[(int) $row['id']] = (string) $row['name'];
        }

        $out = [];
        $seen = [];
        foreach ($links as $l) {
            $a = (int) $l['appliances_id'];
            $r = (int) $l['repos_id'];
            // One row per (Appliance, repository): the Api gives one link per way it was made.
            if (!isset($repos[$r], $names[$a]) || isset($seen[$a . '|' . $r])) {
                continue;
            }
            $seen[$a . '|' . $r] = true;
            $version = mb_substr(trim((string) ($repos[$r]['version_name'] ?? '')), 0, 100);
            $out[] = ['appliances_id' => $a, 'appliance' => $names[$a], 'repos_id' => $r, 'repo' => $repos[$r],
                'last' => $version === '' ? null : self::lastPush($a, $r, $version)];
        }
        return $out;
    }

    /**
     * Import what changed. One link's failure never stops the others.
     *
     * @return array{ok: bool, status: string, value: float|null, message: string}
     */
    public static function run(): array
    {
        try {
            $links = self::links();
        } catch (\RuntimeException $e) {
            return ['ok' => false, 'status' => 'error', 'value' => null,
                'message' => mb_substr($e->getMessage() . '; nothing imported', 0, 255)];
        }
        if ($links === []) {
            return ['ok' => false, 'status' => 'skipped', 'value' => null,
                'message' => 'no Appliance has a GitHub repository link in githubrepos; nothing imported'];
        }

        $plans = [];
        $imported = 0;
        $errors = [];
        $unmatched = [];
        $viaApi = GithubSource::apiRevision() >= 1;
        foreach ($links as $l) {
            if ($viaApi) {
                $answer = GithubSource::supplyChain($l['repos_id']);
                if (empty($answer['ok'])) {
                    // Could not read: import nothing and forget nothing for this link.
                    $errors[] = sprintf('Appliance #%d: githubrepos supply chain could not be read (%s)',
                        $l['appliances_id'], (string) ($answer['error'] ?? ''));
                    continue;
                }
                $supply = GithubSource::supplyForPlan($answer);
            } else {
                $supply = \GlpiPlugin\Githubrepos\SupplyChain::forRepo($l['repos_id']);
            }
            $plan = ProductSbomPlan::plan($l['repo'], $supply, $l['last']);
            $plans[] = $plan;
            foreach ($plan['unmatched_ids'] as $id) {
                $unmatched[$id] = true;
            }
            if ($plan['action'] !== ProductSbomPlan::IMPORT) {
                continue;
            }
            $error = self::import($l, $plan);
            if ($error === '') {
                $imported++;
            } else {
                $errors[] = sprintf('Appliance #%d: %s', $l['appliances_id'], $error);
            }
        }

        $c = ProductSbomPlan::counts($plans);
        $message = sprintf(
            'imported %d; unchanged %d; no release or tag %d; no SBOM %d; too large %d; unmatched alerts %d',
            $imported, $c[ProductSbomPlan::UNCHANGED], $c[ProductSbomPlan::NO_RELEASE], $c[ProductSbomPlan::NO_SBOM],
            $c[ProductSbomPlan::TOO_LARGE], $c['unmatched']
        );
        if ($unmatched !== []) {
            $ids = array_keys($unmatched);
            sort($ids, SORT_STRING);
            $message .= ' (' . implode(', ', array_slice($ids, 0, 5)) . (count($ids) > 5 ? ', ...' : '') . ')';
        }
        if ($errors !== []) {
            $message .= '; not imported: ' . implode('; ', array_slice($errors, 0, 3));
        }

        return ['ok' => $errors === [], 'status' => $errors === [] ? 'ok' : 'error', 'value' => (float) $imported,
            'message' => mb_substr($message, 0, 255)];
    }

    /**
     * importSbom() first; only when it succeeded, delete the SBOM grcbridge itself imported earlier for the same
     * (Appliance, repository, version), and only if grcmanager still has it on that Appliance. deleteSbom() keeps the
     * VEX statements (they are per Appliance and version), so a person's triage applies to the new document.
     *
     * @return string '' on success, else the reason
     */
    private static function import(array $link, array $plan): string
    {
        global $DB;

        $fileName = ProductSbomPlan::fileName((string) ($link['repo']['full_name'] ?? ''), $plan['version']);
        $res = \GlpiPlugin\Grcmanager\ProductSbom::importSbom($link['appliances_id'], $plan['version'], $plan['document'], $fileName);
        if ((string) ($res['error'] ?? '') !== '' || (int) ($res['id'] ?? 0) <= 0) {
            return 'grcmanager refused the document (' . (string) ($res['error'] ?? 'no id') . ')';
        }
        $newId = (int) $res['id'];

        $last = $link['last'];
        $oldId = (int) ($last['grc_sboms_id'] ?? 0);
        if ($oldId > 0 && $oldId !== $newId
            && \GlpiPlugin\Grcmanager\ProductSbom::applianceOfSbom($oldId) === $link['appliances_id']) {
            \GlpiPlugin\Grcmanager\ProductSbom::deleteSbom($oldId);
        }

        $row = [
            'appliances_id'   => $link['appliances_id'],
            'repos_id'        => $link['repos_id'],
            'product_version' => $plan['version'],
            'sha256'          => $plan['sha256'],
            'grc_sboms_id'    => $newId,
            'components'      => (int) ($res['components'] ?? $plan['components']),
            'vulnerabilities' => (int) ($res['vulnerabilities'] ?? 0),
            'unmatched'       => $plan['unmatched'],
            'pushed_at'       => date('Y-m-d H:i:s'),
        ];
        if ($last !== null) {
            $DB->update(self::TABLE, $row, ['id' => (int) $last['id']]);
        } else {
            $DB->insert(self::TABLE, $row);
        }
        return '';
    }

    /** @return ?array the push row of (Appliance, repository, version) */
    private static function lastPush(int $appliancesId, int $reposId, string $version): ?array
    {
        global $DB;
        $row = $DB->request([
            'FROM'  => self::TABLE,
            'WHERE' => ['appliances_id' => $appliancesId, 'repos_id' => $reposId, 'product_version' => $version],
            'LIMIT' => 1,
        ])->current();
        return $row === null || $row === false ? null : $row;
    }
}
