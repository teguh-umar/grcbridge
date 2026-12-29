<?php
// src/GithubSource.php - githubrepos as a source, read through its public read contract (0.1.4).
//
// githubrepos 0.3.0-rc3 and later ship GlpiPlugin\Githubrepos\Api (VERSION 1, REVISION only goes up, keys only
// added), on the same rules as backupinfo's and sophosinfo's Api. With Api::VERSION 1 and REVISION >= 1 grcbridge
// reads githubrepos only through it: links(), repository(), supplyChain(). No githubrepos table and no internal
// class (RepoMap, SupplyChain, Repo) is read then, so a new githubrepos release needs no grcbridge release.
//
// A githubrepos without the Api (0.2.0, 0.3.0-rc1, 0.3.0-rc2) is still read the old way, and only on the versions
// in Guards::TESTED_GITHUBREPOS / TESTED_GITHUBREPOS_SBOM.
//
// The Api never throws: a read it could not do comes back as ok = false. Then grcbridge writes nothing for what
// it could not read, and forgets nothing (no push row and no grcmanager SBOM is removed).
namespace GlpiPlugin\Grcbridge;

final class GithubSource
{
    public const API = '\\GlpiPlugin\\Githubrepos\\Api';

    /** Api methods each source calls (all public static). */
    public const METHODS = [
        'code_repository' => ['links', 'repository'],
        'product_sbom'    => ['links', 'repository', 'supplyChain'],
        'cve_tickets'     => ['links', 'repository', 'supplyChain'],
    ];

    /**
     * Api::REVISION of githubrepos; 0 when there is no Api, the plugin is not loaded, or Api::VERSION is not 1
     * (VERSION changes only on a breaking change: then the version lists decide again).
     */
    public static function apiRevision(): int
    {
        if (!class_exists(self::API)
            || !defined(self::API . '::VERSION')
            || !defined(self::API . '::REVISION')
            || (int) constant(self::API . '::VERSION') !== 1) {
            return 0;
        }

        return (int) constant(self::API . '::REVISION');
    }

    /** Every Api method $source calls is there, public and static. */
    public static function checkMethods(string $source, ?string $api = null): array
    {
        $api ??= self::API;
        foreach (self::METHODS[$source] ?? [] as $method) {
            if (!method_exists($api, $method)) {
                return ['ok' => false, 'reason' => sprintf('githubrepos Api::%s() missing', $method)];
            }
            $rm = new \ReflectionMethod($api, $method);
            if (!$rm->isPublic() || !$rm->isStatic()) {
                return ['ok' => false, 'reason' => sprintf('githubrepos Api::%s() is not public static', $method)];
            }
        }

        return ['ok' => true, 'reason' => ''];
    }

    /**
     * code_repository's links from Api::links() rows. PURE. Only a link a person made counts (how 'confirmed' or
     * 'both', with its link row id), as RepoMap::links() gave before: the earliest link row first. Links made only
     * by the Git URL or the GitHub topic are left out.
     *
     * @param list<array> $apiLinks Api::links()['links']
     * @return list<array{id:int, appliances_id:int, repos_id:int}>
     */
    public static function codeLinks(array $apiLinks): array
    {
        $out = [];
        foreach ($apiLinks as $l) {
            if (!in_array((string) ($l['how'] ?? ''), ['confirmed', 'both'], true) || ($l['map_id'] ?? null) === null) {
                continue;
            }
            $out[] = ['id' => (int) $l['map_id'], 'appliances_id' => (int) ($l['appliances_id'] ?? 0),
                'repos_id' => (int) ($l['repos_id'] ?? 0)];
        }

        return $out;
    }

    /**
     * Api::supplyChain() in the shape ProductSbomPlan::plan() takes. PURE. null when the repository has no row yet
     * (found = false), as SupplyChain::forRepo() gave. Call only with an ok answer.
     */
    public static function supplyForPlan(array $supply): ?array
    {
        return empty($supply['found']) ? null : $supply;
    }

    /** @return array{ok:bool, error:string, links:list<array>} */
    public static function links(): array
    {
        $r = call_user_func([self::API, 'links']);

        return is_array($r) ? $r + ['ok' => false, 'error' => 'unreadable answer', 'links' => []]
            : ['ok' => false, 'error' => 'unreadable answer', 'links' => []];
    }

    public static function repository(int $reposId): ?array
    {
        $r = call_user_func([self::API, 'repository'], $reposId);

        return is_array($r) ? $r : null;
    }

    /** @return array{ok:bool, error:string, found:bool} plus the Api's other keys */
    public static function supplyChain(int $reposId): array
    {
        $r = call_user_func([self::API, 'supplyChain'], $reposId);

        return is_array($r) ? $r + ['ok' => false, 'error' => 'unreadable answer', 'found' => false]
            : ['ok' => false, 'error' => 'unreadable answer', 'found' => false];
    }
}
