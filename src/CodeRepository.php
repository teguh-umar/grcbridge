<?php
// src/CodeRepository.php - code_repository source (0.1.0-rc29): fills grcmanager's secure-development
// "Code repository" from githubrepos' repository links. Reads githubrepos and grcmanager; writes ONLY
// through grcmanager's own ApplicationSecurity::saveFor() (never a grcmanager table), and only an empty
// address or a missing sheet. The rules are in Aggregate\CodeRepositoryPlan (pure, tested offline).
namespace GlpiPlugin\Grcbridge;

use GlpiPlugin\Grcbridge\Aggregate\CodeRepositoryPlan;

final class CodeRepository
{
    /** Config context and key of the admin's choices: JSON {"<appliances_id>": <githubrepos _repos id>}. */
    public const CONFIG_CONTEXT = 'plugin:grcbridge';
    public const CHOICES_KEY = 'code_repository_choices';

    /**
     * The plan for every Appliance with at least one repository link, plus the Appliance names.
     *
     * @return array{plan: array<int, array>, names: array<int, string>, repos: array<int, array>}
     */
    public static function currentPlan(): array
    {
        global $DB;

        $links = [];
        $nodes = [];
        foreach (\GlpiPlugin\Githubrepos\RepoMap::links() as $link) {
            $links[] = $link;
            $nodes[(int) $link['connection_id']][] = (string) $link['node_id'];
        }

        // _repos rows of the linked repositories, and the repomap link -> _repos id.
        $repos = [];
        $repoIdByNode = [];
        foreach ($nodes as $connectionId => $nodeIds) {
            foreach ($DB->request([
                'SELECT' => ['id', 'connection_id', 'node_id', 'full_name', 'html_url'],
                'FROM'   => \GlpiPlugin\Githubrepos\Repo::getTable(),
                'WHERE'  => ['connection_id' => $connectionId, 'node_id' => array_values(array_unique($nodeIds))],
            ]) as $row) {
                $repos[(int) $row['id']] = ['html_url' => (string) $row['html_url'], 'full_name' => (string) $row['full_name']];
                $repoIdByNode[$connectionId . '|' . $row['node_id']] = (int) $row['id'];
            }
        }

        // Only Appliances that still exist and are not in the trash.
        $applianceIds = array_values(array_unique(array_map(static fn (array $l): int => (int) $l['appliances_id'], $links)));
        $names = [];
        if ($applianceIds !== []) {
            foreach ($DB->request([
                'SELECT' => ['id', 'name'],
                'FROM'   => \Appliance::getTable(),
                'WHERE'  => ['id' => $applianceIds, 'is_deleted' => 0],
            ]) as $row) {
                $names[(int) $row['id']] = (string) $row['name'];
            }
        }

        $planLinks = [];
        foreach ($links as $link) {
            $key = (int) $link['connection_id'] . '|' . $link['node_id'];
            if (isset($repoIdByNode[$key], $names[(int) $link['appliances_id']])) {
                $planLinks[] = ['id' => (int) $link['id'], 'appliances_id' => (int) $link['appliances_id'], 'repos_id' => $repoIdByNode[$key]];
            }
        }

        // Existing sheets (read only): appliances_id => repository_url.
        $profiles = [];
        if ($names !== []) {
            foreach ($DB->request([
                'SELECT' => ['appliances_id', 'repository_url'],
                'FROM'   => \GlpiPlugin\Grcmanager\ApplicationSecurity::getTable(),
                'WHERE'  => ['appliances_id' => array_keys($names)],
            ]) as $row) {
                $profiles[(int) $row['appliances_id']] = (string) $row['repository_url'];
            }
        }

        return [
            'plan'  => CodeRepositoryPlan::plan($planLinks, $repos, $profiles, self::choices()),
            'names' => $names,
            'repos' => $repos,
        ];
    }

    /**
     * Apply the plan: FILL and CREATE only, through grcmanager's ApplicationSecurity::saveFor().
     *
     * @return array{ok: bool, status: string, value: float|null, message: string}
     */
    public static function run(): array
    {
        $current = self::currentPlan();
        $plan = $current['plan'];
        if ($plan === []) {
            return ['ok' => false, 'status' => 'skipped', 'value' => null,
                'message' => 'no Appliance has a GitHub repository link in githubrepos; nothing written'];
        }

        $written = 0;
        $errors = [];
        foreach ($plan as $appliance => $row) {
            if (!in_array($row['action'], [CodeRepositoryPlan::FILL, CodeRepositoryPlan::CREATE], true)) {
                continue;
            }
            $sheet = \GlpiPlugin\Grcmanager\ApplicationSecurity::getForAppliance($appliance);
            // Re-check just before the write: a person may have filled the address meanwhile.
            if ($sheet !== null && trim((string) ($sheet['repository_url'] ?? '')) !== '') {
                continue;
            }
            $error = \GlpiPlugin\Grcmanager\ApplicationSecurity::saveFor(
                $appliance,
                CodeRepositoryPlan::sheetInput($sheet, $row['address'])
            );
            if ($error === null) {
                $written++;
            } else {
                $errors[] = sprintf('Appliance #%d: %s', $appliance, $error);
            }
        }

        $c = CodeRepositoryPlan::counts($plan);
        $message = sprintf(
            'written %d (filled %d, sheets created %d); already set %d; differs %d (left as is); '
            . 'several repositories %d; no usable address %d',
            $written, $c[CodeRepositoryPlan::FILL], $c[CodeRepositoryPlan::CREATE], $c[CodeRepositoryPlan::ALREADY],
            $c[CodeRepositoryPlan::DIFFERS], $c['several'], $c[CodeRepositoryPlan::SKIP]
        );
        if ($errors !== []) {
            $message .= '; not saved: ' . implode('; ', array_slice($errors, 0, 5));
        }

        return ['ok' => $errors === [], 'status' => $errors === [] ? 'ok' : 'error', 'value' => (float) $written, 'message' => $message];
    }

    /** @return array<int, int> appliances_id => githubrepos _repos id */
    public static function choices(): array
    {
        $raw = \Config::getConfigurationValues(self::CONFIG_CONTEXT, [self::CHOICES_KEY])[self::CHOICES_KEY] ?? '';
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        $out = [];
        foreach (is_array($decoded) ? $decoded : [] as $appliance => $repo) {
            if ((int) $appliance > 0 && (int) $repo > 0) {
                $out[(int) $appliance] = (int) $repo;
            }
        }

        return $out;
    }

    /**
     * Store the admin's choice for one Appliance. Accepted only when the repository is really linked to
     * that Appliance; repos_id 0 removes the choice (back to the first repository).
     */
    public static function choose(int $appliancesId, int $reposId): bool
    {
        $choices = self::choices();
        if ($reposId === 0) {
            unset($choices[$appliancesId]);
        } else {
            $row = self::currentPlan()['plan'][$appliancesId] ?? null;
            if ($row === null || !in_array($reposId, $row['candidates'], true)) {
                return false;
            }
            $choices[$appliancesId] = $reposId;
        }
        \Config::setConfigurationValues(self::CONFIG_CONTEXT, [self::CHOICES_KEY => json_encode($choices, JSON_FORCE_OBJECT)]);

        return true;
    }
}
