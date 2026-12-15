<?php
// src/Aggregate/CodeRepositoryPlan.php - PURE. Which grcmanager secure-development sheets get a code
// repository address from githubrepos, and in which form. No DB, no GLPI: the caller reads and writes.
namespace GlpiPlugin\Grcbridge\Aggregate;

/**
 * code_repository (0.1.0-rc29, design: suite docs/grcbridge-code-repository-design.md, owner decisions
 * 2026-12-15):
 *  - the address is written WITHOUT http(s)://, as the SSH short form git@<host>:<owner>/<repo>.git
 *    (a URL in a form field trips the production WAF when someone later saves the sheet);
 *  - only an EMPTY repository_url is filled; a set one is never overwritten, and is reported as
 *    "differs" when it names another repository;
 *  - an Appliance with several linked repositories gets the one the admin chose, else the first
 *    (the earliest link, lowest repomap id);
 *  - an Appliance without a sheet gets one with only the address.
 */
final class CodeRepositoryPlan
{
    /** grcmanager's repository_url column is VARCHAR(255). */
    public const MAX_LENGTH = 255;

    public const FILL = 'fill';        // sheet exists, address empty: write it
    public const CREATE = 'create';    // no sheet: create one with only the address
    public const ALREADY = 'already';  // sheet already names this repository
    public const DIFFERS = 'differs';  // sheet names another address: left alone, listed
    public const SKIP = 'skip';        // no usable address (see reason)

    /** One GitHub path segment, as grcmanager's own parser accepts it (CodeSecurityRules). */
    private const SEGMENT = '/^[A-Za-z0-9_.\-]{1,100}$/';

    /**
     * GitHub web address -> SSH short form, null when it is not https://<host>/<owner>/<repo>.
     * "https://github.com/acme/app" -> "git@github.com:acme/app.git".
     */
    public static function sshAddress(string $htmlUrl): ?string
    {
        $parts = parse_url(trim($htmlUrl));
        if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['https', 'http'], true)) {
            return null;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (preg_match('/^[a-z0-9]([a-z0-9.\-]*[a-z0-9])?$/', $host) !== 1 || isset($parts['user']) || isset($parts['port'])) {
            return null;
        }
        $segments = explode('/', trim((string) ($parts['path'] ?? ''), '/'));
        if (count($segments) !== 2) {
            return null;
        }
        $segments[1] = (string) preg_replace('/\.git$/i', '', $segments[1]);
        foreach ($segments as $segment) {
            if (preg_match(self::SEGMENT, $segment) !== 1 || $segment === '.' || $segment === '..') {
                return null;
            }
        }
        $address = 'git@' . $host . ':' . $segments[0] . '/' . $segments[1] . '.git';

        return strlen($address) <= self::MAX_LENGTH ? $address : null;
    }

    /**
     * "host/owner/repo" in lower case for any address form grcmanager accepts (https://, http://,
     * ssh://[user@]host[:port]/..., user@host:path, with or without .git), null if unreadable.
     * Used only to compare an existing address with the chosen repository.
     */
    public static function identity(string $address): ?string
    {
        $address = trim($address);
        if (preg_match('#^[A-Za-z0-9_.\-]+@([A-Za-z0-9.\-]+):(?!//)(.+)$#', $address, $m) === 1) {
            $host = $m[1];
            $path = $m[2];
        } else {
            $parts = parse_url($address);
            if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['https', 'http', 'ssh'], true)) {
                return null;
            }
            $host = (string) ($parts['host'] ?? '');
            $path = (string) ($parts['path'] ?? '');
        }
        $path = (string) preg_replace('/\.git$/i', '', trim($path, '/'));
        if ($host === '' || $path === '') {
            return null;
        }

        return strtolower($host . '/' . $path);
    }

    /**
     * @param list<array{id: int|string, appliances_id: int|string, repos_id: int|string}> $links
     *        real links only (githubrepos RepoMap::links()), with the repository's id in _repos
     * @param array<int, array{html_url: string, full_name?: string}> $repos      _repos id => row
     * @param array<int, string>                                      $profiles   appliances_id => repository_url (sheet exists)
     * @param array<int, int>                                         $choices    appliances_id => _repos id chosen by the admin
     * @return array<int, array{appliances_id: int, action: string, repos_id: int, address: string,
     *         current: string, candidates: list<int>, reason: string}> keyed by appliances_id, ascending
     */
    public static function plan(array $links, array $repos, array $profiles, array $choices): array
    {
        // Every repository linked to each Appliance, in link order (lowest repomap id first).
        usort($links, static fn (array $a, array $b): int => (int) $a['id'] <=> (int) $b['id']);
        $byAppliance = [];
        foreach ($links as $link) {
            $appliance = (int) $link['appliances_id'];
            $repo = (int) $link['repos_id'];
            if ($appliance <= 0 || $repo <= 0 || !isset($repos[$repo])) {
                continue;
            }
            if (!in_array($repo, $byAppliance[$appliance] ?? [], true)) {
                $byAppliance[$appliance][] = $repo;
            }
        }
        ksort($byAppliance);

        $out = [];
        foreach ($byAppliance as $appliance => $candidates) {
            $chosen = (int) ($choices[$appliance] ?? 0);
            $repo = in_array($chosen, $candidates, true) ? $chosen : $candidates[0];
            $row = ['appliances_id' => $appliance, 'action' => self::SKIP, 'repos_id' => $repo, 'address' => '',
                'current' => '', 'candidates' => $candidates, 'reason' => ''];

            $address = self::sshAddress((string) ($repos[$repo]['html_url'] ?? ''));
            if ($address === null) {
                $row['reason'] = 'repository address is not a GitHub https://host/owner/repo address';
                $out[$appliance] = $row;
                continue;
            }
            $row['address'] = $address;

            if (!array_key_exists($appliance, $profiles)) {
                $row['action'] = self::CREATE;
            } elseif (trim((string) $profiles[$appliance]) === '') {
                $row['action'] = self::FILL;
            } else {
                $row['current'] = (string) $profiles[$appliance];
                $row['action'] = self::identity($row['current']) === self::identity($address) ? self::ALREADY : self::DIFFERS;
            }
            $out[$appliance] = $row;
        }

        return $out;
    }

    /**
     * The sheet to hand to grcmanager's ApplicationSecurity::saveFor(): the existing sheet with ONLY
     * the address replaced (saveFor() sanitizes the whole form, and a key not passed falls back to its
     * default). Array spread on purpose: "+" would keep the old, empty address.
     *
     * @param array<string, mixed>|null $sheet
     * @return array<string, mixed>
     */
    public static function sheetInput(?array $sheet, string $address): array
    {
        return array_merge($sheet ?? [], ['repository_url' => $address]);
    }

    /** @param array<int, array{action: string}> $plan @return array<string, int> action => count */
    public static function counts(array $plan): array
    {
        $counts = [self::FILL => 0, self::CREATE => 0, self::ALREADY => 0, self::DIFFERS => 0, self::SKIP => 0, 'several' => 0];
        foreach ($plan as $row) {
            $counts[$row['action']]++;
            if (count($row['candidates'] ?? []) > 1) {
                $counts['several']++;
            }
        }

        return $counts;
    }
}
