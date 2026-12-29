<?php
// src/Aggregate/ProductSbomPlan.php - product_sbom source (0.1.0-rc31), the pure part: githubrepos' SPDX SBOM and
// open Dependabot alerts of one repository become one CycloneDX 1.5 document for grcmanager's ProductSbom::importSbom().
// Design: githubrepos docs/superpowers/specs/2026-12-16-sbom-sca-design.md, part 2 (decisions D1-D3, 2026-12-16).
//
// The document NEVER holds an `analysis` object: grcmanager saves a VEX statement for every vulnerability that has
// one, and replaces a statement a person wrote. Triage stays a human act. No serialNumber and no timestamp, and every
// list is sorted, so the same input always gives the same bytes (the hash decides whether to import again).
namespace GlpiPlugin\Grcbridge\Aggregate;

final class ProductSbomPlan
{
    public const IMPORT    = 'import';
    public const UNCHANGED = 'unchanged';
    public const NO_RELEASE = 'no_release';
    public const NO_SBOM   = 'no_sbom';
    public const TOO_LARGE = 'too_large';

    /**
     * Repository versions that are a product version: a GitHub release, or else a Git tag (user decision 2026-12-29,
     * amends D3). Its name is the product version. A repository with neither ('none' or '') is not imported.
     */
    public const VERSION_KINDS = ['release', 'tag'];

    /** grcmanager's SbomParser limits (2.110.0). */
    public const MAX_BYTES      = 10 * 1024 * 1024;
    public const MAX_COMPONENTS = 10000;

    /** GitHub's ecosystem (alert) => purl type. */
    public const PURL_TYPES = [
        'NPM' => 'npm', 'PIP' => 'pypi', 'COMPOSER' => 'composer', 'MAVEN' => 'maven', 'NUGET' => 'nuget',
        'RUBYGEMS' => 'gem', 'GO' => 'golang', 'RUST' => 'cargo', 'ACTIONS' => 'githubactions', 'PUB' => 'pub',
        'ERLANG' => 'hex', 'SWIFT' => 'swift',
    ];

    /** GitHub's severity words => CycloneDX severity. */
    private const SEVERITY = ['critical' => 'critical', 'high' => 'high', 'moderate' => 'medium', 'low' => 'low'];

    /**
     * The plan for one (Appliance, repository) link.
     *
     * @param array{version_kind?:string, version_name?:string, full_name?:string, html_url?:string} $repo githubrepos _repos row
     * @param ?array $supply githubrepos SupplyChain::forRepo() (null: no row)
     * @param ?array{sha256:string} $lastPush this link's last push for the same version (null: none)
     * @return array{action:string, version:string, reason:string, document:string, sha256:string,
     *               components:int, vulnerabilities:int, unmatched:int, unmatched_ids:list<string>}
     */
    public static function plan(array $repo, ?array $supply, ?array $lastPush): array
    {
        $out = ['action' => '', 'version' => '', 'reason' => '', 'document' => '', 'sha256' => '',
            'components' => 0, 'vulnerabilities' => 0, 'unmatched' => 0, 'unmatched_ids' => []];

        $version = trim((string) ($repo['version_name'] ?? ''));
        if (!self::hasVersion($repo)) {
            return ['action' => self::NO_RELEASE, 'reason' => 'no GitHub release or tag'] + $out;
        }
        $out['version'] = mb_substr($version, 0, 100);
        if ($supply === null || (string) ($supply['sbom_status'] ?? '') !== 'ok' || (string) ($supply['sbom_json'] ?? '') === '') {
            $state = $supply === null ? 'never read' : (string) ($supply['sbom_status'] ?? '');
            return ['action' => self::NO_SBOM, 'reason' => 'no usable SBOM in githubrepos (' . ($state === '' ? 'unknown' : $state) . ')'] + $out;
        }

        $built = self::document((string) $supply['sbom_json'], (array) ($supply['alerts'] ?? []),
            (string) ($repo['full_name'] ?? ''), $out['version'], (string) ($repo['html_url'] ?? ''));
        if ($built['error'] !== '') {
            return ['action' => self::NO_SBOM, 'reason' => $built['error']] + $out;
        }
        if ($built['components'] > self::MAX_COMPONENTS || strlen($built['json']) > self::MAX_BYTES) {
            return ['action' => self::TOO_LARGE, 'reason' => sprintf('%d components, %d bytes: over grcmanager\'s limits',
                $built['components'], strlen($built['json']))] + $out;
        }
        $sha = hash('sha256', $built['json']);
        $out = ['document' => $built['json'], 'sha256' => $sha, 'components' => $built['components'],
            'vulnerabilities' => $built['vulnerabilities'], 'unmatched' => count($built['unmatched']),
            'unmatched_ids' => $built['unmatched']] + $out;

        if ($lastPush !== null && hash_equals((string) ($lastPush['sha256'] ?? ''), $sha)) {
            return ['action' => self::UNCHANGED] + $out;
        }
        return ['action' => self::IMPORT] + $out;
    }

    /** The repository has a product version: a release or a tag, with a name. PURE. */
    public static function hasVersion(array $repo): bool
    {
        return in_array((string) ($repo['version_kind'] ?? ''), self::VERSION_KINDS, true)
            && trim((string) ($repo['version_name'] ?? '')) !== '';
    }

    /**
     * SPDX 2.x JSON (the `sbom` object GitHub returns) + alerts => CycloneDX 1.5 JSON.
     *
     * @param list<array> $alerts githubrepos alert rows (alert_number, ghsa, cve, severity, cvss, ecosystem, package_name, summary)
     * @return array{error:string, json:string, components:int, vulnerabilities:int, unmatched:list<string>}
     */
    public static function document(string $spdxJson, array $alerts, string $fullName, string $version, string $htmlUrl): array
    {
        $fail = static fn (string $why): array => ['error' => $why, 'json' => '', 'components' => 0, 'vulnerabilities' => 0, 'unmatched' => []];
        $spdx = json_decode($spdxJson, true, 64);
        if (!is_array($spdx) || !str_starts_with((string) ($spdx['spdxVersion'] ?? ''), 'SPDX-2.')) {
            return $fail('the SBOM in githubrepos is not SPDX 2.x JSON');
        }

        $components = self::components($spdx);

        // One vulnerability per advisory: the CVE when there is one, else the GHSA id.
        $byId = [];
        $unmatched = [];
        foreach ($alerts as $a) {
            $id = self::vulnerabilityId($a);
            if ($id === '') {
                continue;
            }
            $refs = self::affected($components, (string) ($a['ecosystem'] ?? ''), (string) ($a['package_name'] ?? ''));
            if ($refs === []) {
                $unmatched[$id] = true;
                continue;
            }
            $v = $byId[$id] ?? ['id' => $id, 'refs' => [], 'cvss' => null, 'severity' => '', 'number' => PHP_INT_MAX, 'summary' => ''];
            $v['refs'] = array_values(array_unique(array_merge($v['refs'], $refs)));
            $cvss = $a['cvss'] ?? null;
            if (is_numeric($cvss)) {
                $v['cvss'] = max((float) ($v['cvss'] ?? 0.0), round((float) $cvss, 1));
            }
            $sev = self::SEVERITY[strtolower((string) ($a['severity'] ?? ''))] ?? '';
            if ($sev !== '' && self::severityRank($sev) < self::severityRank($v['severity'])) {
                $v['severity'] = $sev;
            }
            $n = (int) ($a['alert_number'] ?? 0);
            if ($n > 0 && $n < $v['number']) {
                $v['number'] = $n;
                $v['summary'] = self::plain((string) ($a['summary'] ?? ''), 512);
            }
            $byId[$id] = $v;
        }
        ksort($byId, SORT_STRING);
        foreach (array_keys($byId) as $id) {
            unset($unmatched[$id]);   // the same advisory matched through another alert
        }

        $vulnerabilities = [];
        foreach ($byId as $v) {
            sort($v['refs'], SORT_STRING);
            $entry = ['id' => $v['id']];
            $rating = [];
            if ($v['cvss'] !== null) {
                $rating['score'] = $v['cvss'];
            }
            if ($v['severity'] !== '') {
                $rating['severity'] = $v['severity'];
            }
            if ($rating !== []) {
                $entry['ratings'] = [$rating];
            }
            if ($v['summary'] !== '') {
                $entry['description'] = $v['summary'];
            }
            $url = self::alertUrl($htmlUrl, $v['number'] === PHP_INT_MAX ? 0 : $v['number']);
            $entry['source'] = $url === '' ? ['name' => 'GitHub'] : ['name' => 'GitHub', 'url' => $url];
            $entry['affects'] = array_map(static fn (string $r): array => ['ref' => $r], $v['refs']);
            $vulnerabilities[] = $entry;
        }

        $doc = [
            'bomFormat'   => 'CycloneDX',
            'specVersion' => '1.5',
            'version'     => 1,
            'metadata'    => [
                'tools'     => [['vendor' => 'Berkah Suite for GLPI', 'name' => 'grcbridge product_sbom']],
                'component' => ['type' => 'application', 'bom-ref' => 'product', 'name' => $fullName === '' ? 'repository' : $fullName,
                    'version' => $version],
            ],
            'components'  => array_map(static function (array $c): array {
                $out = ['type' => 'library', 'bom-ref' => $c['bom-ref'], 'name' => $c['name']];
                if ($c['version'] !== '') {
                    $out['version'] = $c['version'];
                }
                if ($c['purl'] !== '') {
                    $out['purl'] = $c['purl'];
                }
                if ($c['license'] !== '') {
                    $out['licenses'] = [['expression' => $c['license']]];
                }
                return $out;
            }, $components),
        ];
        if ($vulnerabilities !== []) {
            $doc['vulnerabilities'] = $vulnerabilities;
        }
        $json = json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            return $fail('the CycloneDX document could not be encoded');
        }
        $ids = array_keys($unmatched);
        sort($ids, SORT_STRING);

        return ['error' => '', 'json' => $json, 'components' => count($components), 'vulnerabilities' => count($vulnerabilities),
            'unmatched' => $ids];
    }

    /**
     * Every SPDX package except the one(s) the document describes (the repository itself), sorted by bom-ref.
     *
     * @return list<array{bom-ref:string, name:string, version:string, purl:string, license:string}>
     */
    public static function components(array $spdx): array
    {
        $described = [];
        foreach ((array) ($spdx['documentDescribes'] ?? []) as $id) {
            $described[(string) $id] = true;
        }
        $docId = (string) ($spdx['SPDXID'] ?? 'SPDXRef-DOCUMENT');
        foreach ((array) ($spdx['relationships'] ?? []) as $rel) {
            if (is_array($rel) && (string) ($rel['relationshipType'] ?? '') === 'DESCRIBES'
                && (string) ($rel['spdxElementId'] ?? '') === $docId) {
                $described[(string) ($rel['relatedSpdxElement'] ?? '')] = true;
            }
        }

        // In SPDXID order, so which of two packages with the same purl keeps it never depends on GitHub's order.
        $packages = array_values(array_filter((array) ($spdx['packages'] ?? []), 'is_array'));
        usort($packages, static fn (array $a, array $b): int => strcmp((string) ($a['SPDXID'] ?? ''), (string) ($b['SPDXID'] ?? '')));
        $out = [];
        $used = [];
        foreach ($packages as $p) {
            $spdxId = (string) ($p['SPDXID'] ?? '');
            $name = self::plain((string) ($p['name'] ?? ''), 255);
            if ($name === '' || isset($described[$spdxId])) {
                continue;
            }
            $purl = '';
            foreach ((array) ($p['externalRefs'] ?? []) as $ref) {
                if (is_array($ref) && (string) ($ref['referenceType'] ?? '') === 'purl'
                    && str_starts_with((string) ($ref['referenceLocator'] ?? ''), 'pkg:')) {
                    $purl = self::plain((string) $ref['referenceLocator'], 512);
                    break;
                }
            }
            $ref = $purl !== '' && !isset($used[$purl]) ? $purl : ($spdxId !== '' && !isset($used[$spdxId]) ? $spdxId : '');
            if ($ref === '') {
                continue;   // a second package with the same purl and no own id: nothing to refer to
            }
            $used[$ref] = true;
            $out[] = [
                'bom-ref' => $ref,
                'name'    => $name,
                'version' => self::plain((string) ($p['versionInfo'] ?? ''), 100),
                'purl'    => $purl,
                'license' => self::license($p),
            ];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['bom-ref'], $b['bom-ref']));
        return $out;
    }

    /** licenseConcluded, else licenseDeclared; NOASSERTION and NONE dropped. */
    public static function license(array $package): string
    {
        foreach (['licenseConcluded', 'licenseDeclared'] as $key) {
            $v = self::plain((string) ($package[$key] ?? ''), 255);
            if ($v !== '' && !in_array(strtoupper($v), ['NOASSERTION', 'NONE'], true)) {
                return $v;
            }
        }
        return '';
    }

    /**
     * The bom-refs of every component whose purl type and name match the alert's ecosystem and package (any
     * version: an alert does not say which installed version it is about).
     *
     * @param list<array{bom-ref:string, purl:string}> $components
     * @return list<string>
     */
    public static function affected(array $components, string $ecosystem, string $package): array
    {
        $type = self::PURL_TYPES[strtoupper($ecosystem)] ?? '';
        if ($type === '' || trim($package) === '') {
            return [];
        }
        $want = self::normalName($type, $type === 'maven' ? str_replace(':', '/', $package) : $package);
        $refs = [];
        foreach ($components as $c) {
            $p = self::parsePurl((string) ($c['purl'] ?? ''));
            if ($p !== null && $p['type'] === $type && self::normalName($type, $p['name']) === $want) {
                $refs[] = (string) $c['bom-ref'];
            }
        }
        return $refs;
    }

    /**
     * pkg:<type>/<namespace/name>@<version>?qualifiers#subpath => type and full name (namespace included, decoded).
     *
     * @return ?array{type:string, name:string}
     */
    public static function parsePurl(string $purl): ?array
    {
        if (!str_starts_with($purl, 'pkg:')) {
            return null;
        }
        $rest = substr($purl, 4);
        $rest = explode('#', $rest, 2)[0];
        $rest = explode('?', $rest, 2)[0];
        $slash = strpos($rest, '/');
        if ($slash === false || $slash === 0) {
            return null;
        }
        $type = strtolower(substr($rest, 0, $slash));
        $path = substr($rest, $slash + 1);
        // The version starts at the last '@' that does not open a path segment (an unencoded npm scope does).
        $at = strrpos($path, '@');
        if ($at !== false && $at > 0 && $path[$at - 1] !== '/') {
            $path = substr($path, 0, $at);
        }
        $name = implode('/', array_map('rawurldecode', explode('/', trim($path, '/'))));
        return $name === '' ? null : ['type' => $type, 'name' => $name];
    }

    /** Compare names the way the ecosystem does: case-insensitive; PyPI also treats '-', '_' and '.' alike. */
    public static function normalName(string $type, string $name): string
    {
        $n = strtolower(trim($name));
        return $type === 'pypi' ? (string) preg_replace('/[-_.]+/', '-', $n) : $n;
    }

    /** CVE when the alert has one (grcmanager's CVE enrichment and KEV flags apply), else the GHSA id; '' if neither fits. */
    public static function vulnerabilityId(array $alert): string
    {
        $cve = strtoupper(trim((string) ($alert['cve'] ?? '')));
        if (preg_match('/^CVE-\d{4}-\d{4,}$/', $cve) === 1) {
            return $cve;
        }
        $ghsa = trim((string) ($alert['ghsa'] ?? ''));
        return preg_match('/^GHSA(-[23456789cfghjmpqrvwx]{4}){3}$/i', $ghsa) === 1 ? 'GHSA' . strtolower(substr($ghsa, 4)) : '';
    }

    /** The alert on GitHub, built from the repository address (https only), '' when unusable. */
    public static function alertUrl(string $htmlUrl, int $number): string
    {
        $u = rtrim(trim($htmlUrl), '/');
        if ($number < 1 || preg_match('#^https://[A-Za-z0-9.-]+(?::\d+)?/[A-Za-z0-9._-]+/[A-Za-z0-9._-]+$#', $u) !== 1) {
            return '';
        }
        return $u . '/security/dependabot/' . $number;
    }

    /** "<owner>-<repo>-<tag>.cdx.json", only letters, digits, '.', '_' and '-'. */
    public static function fileName(string $fullName, string $version): string
    {
        $safe = static fn (string $s): string => trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $s), '-.');
        $base = $safe($fullName);
        $ver = $safe($version);
        return substr(($base === '' ? 'repository' : $base) . ($ver === '' ? '' : '-' . $ver), 0, 200) . '.cdx.json';
    }

    /** @param list<array{action:string, unmatched:int}> $plans @return array<string,int> */
    public static function counts(array $plans): array
    {
        $c = array_fill_keys([self::IMPORT, self::UNCHANGED, self::NO_RELEASE, self::NO_SBOM, self::TOO_LARGE], 0) + ['unmatched' => 0];
        foreach ($plans as $p) {
            if (isset($c[$p['action']])) {
                $c[$p['action']]++;
            }
            $c['unmatched'] += (int) ($p['unmatched'] ?? 0);
        }
        return $c;
    }

    private static function severityRank(string $s): int
    {
        return match ($s) {
            'critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3, default => 9,
        };
    }

    /** Plain text: no tags, no control characters, cut to $max characters. */
    private static function plain(string $s, int $max): string
    {
        $t = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', strip_tags($s)));
        return mb_substr($t, 0, $max);
    }
}
