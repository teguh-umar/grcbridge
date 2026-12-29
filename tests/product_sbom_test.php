<?php
// tests/product_sbom_test.php - product_sbom (0.1.0-rc31), pure part, offline. Synthetic data only.
// Design: githubrepos docs/superpowers/specs/2026-12-16-sbom-sca-design.md, part 2.
require __DIR__ . '/bootstrap.php';
require GRCBRIDGE_ROOT . '/src/Aggregate/ProductSbomPlan.php';
require GRCBRIDGE_ROOT . '/src/Guards.php';
require_once GRCBRIDGE_ROOT . '/src/GithubSource.php';
require_once GRCBRIDGE_ROOT . '/src/GrcContract.php';
require_once GRCBRIDGE_ROOT . '/src/SourceContract.php';

use GlpiPlugin\Grcbridge\Aggregate\ProductSbomPlan as P;
use GlpiPlugin\Grcbridge\Guards;

$spdx = [
    'spdxVersion' => 'SPDX-2.3',
    'SPDXID' => 'SPDXRef-DOCUMENT',
    'name' => 'com.github.example-org/app-one',
    'documentDescribes' => ['SPDXRef-com.github.example-org-app-one'],
    'packages' => [
        ['SPDXID' => 'SPDXRef-com.github.example-org-app-one', 'name' => 'com.github.example-org/app-one', 'versionInfo' => 'main',
            'externalRefs' => [['referenceCategory' => 'PACKAGE-MANAGER', 'referenceType' => 'purl', 'referenceLocator' => 'pkg:github/example-org/app-one@main']]],
        ['SPDXID' => 'SPDXRef-npm-babel-core-7.22.0', 'name' => 'npm:@babel/core', 'versionInfo' => '7.22.0', 'licenseConcluded' => 'MIT',
            'externalRefs' => [['referenceCategory' => 'PACKAGE-MANAGER', 'referenceType' => 'purl', 'referenceLocator' => 'pkg:npm/%40babel/core@7.22.0']]],
        ['SPDXID' => 'SPDXRef-pip-Django-4.2.0', 'name' => 'pip:Django', 'versionInfo' => '4.2.0', 'licenseConcluded' => 'NOASSERTION', 'licenseDeclared' => 'BSD-3-Clause',
            'externalRefs' => [['referenceCategory' => 'PACKAGE-MANAGER', 'referenceType' => 'purl', 'referenceLocator' => 'pkg:pypi/django@4.2.0']]],
        ['SPDXID' => 'SPDXRef-pip-zope-interface', 'name' => 'pip:zope.interface', 'versionInfo' => '6.0',
            'externalRefs' => [['referenceCategory' => 'PACKAGE-MANAGER', 'referenceType' => 'purl', 'referenceLocator' => 'pkg:pypi/zope.interface@6.0']]],
        ['SPDXID' => 'SPDXRef-maven-jackson', 'name' => 'maven:com.fasterxml.jackson.core:jackson-databind', 'versionInfo' => '2.13.0', 'licenseConcluded' => 'NOASSERTION',
            'externalRefs' => [['referenceCategory' => 'PACKAGE-MANAGER', 'referenceType' => 'purl', 'referenceLocator' => 'pkg:maven/com.fasterxml.jackson.core/jackson-databind@2.13.0']]],
        ['SPDXID' => 'SPDXRef-actions-checkout', 'name' => 'actions:actions/checkout', 'versionInfo' => '4.*.*',
            'externalRefs' => [['referenceCategory' => 'PACKAGE-MANAGER', 'referenceType' => 'purl', 'referenceLocator' => 'pkg:githubactions/actions/checkout@4.%2A.%2A']]],
        ['SPDXID' => 'SPDXRef-no-purl', 'name' => 'vendored-lib', 'versionInfo' => '1.0', 'licenseConcluded' => 'Apache-2.0'],
        ['SPDXID' => 'SPDXRef-npm-babel-core-dup', 'name' => 'npm:@babel/core', 'versionInfo' => '7.22.0',
            'externalRefs' => [['referenceCategory' => 'PACKAGE-MANAGER', 'referenceType' => 'purl', 'referenceLocator' => 'pkg:npm/%40babel/core@7.22.0']]],
        ['SPDXID' => '', 'name' => ''],
    ],
    'relationships' => [['spdxElementId' => 'SPDXRef-DOCUMENT', 'relationshipType' => 'DESCRIBES', 'relatedSpdxElement' => 'SPDXRef-com.github.example-org-app-one']],
];
$spdxJson = json_encode($spdx);
$alerts = [
    ['alert_number' => 7, 'ghsa' => 'GHSA-67hx-6x53-jw92', 'cve' => 'CVE-2023-45133', 'severity' => 'critical', 'cvss' => 9.3,
        'ecosystem' => 'NPM', 'package_name' => '@babel/core', 'summary' => 'Babel <b>arbitrary</b> code execution'],
    ['alert_number' => 3, 'ghsa' => 'GHSA-67hx-6x53-jw92', 'cve' => 'CVE-2023-45133', 'severity' => 'high', 'cvss' => 8.1,
        'ecosystem' => 'NPM', 'package_name' => '@babel/core', 'summary' => 'first alert of the same advisory'],
    ['alert_number' => 5, 'ghsa' => 'GHSA-qrvw-cx5g-wf47', 'cve' => '', 'severity' => 'moderate', 'cvss' => null,
        'ecosystem' => 'PIP', 'package_name' => 'Django', 'summary' => 'Django issue without a CVE'],
    ['alert_number' => 6, 'ghsa' => 'GHSA-2222-3333-4444', 'cve' => '', 'severity' => 'low', 'cvss' => 3.1,
        'ecosystem' => 'PIP', 'package_name' => 'zope_interface', 'summary' => 'normalised PyPI name'],
    ['alert_number' => 8, 'ghsa' => 'GHSA-jjjj-mmmm-pppp', 'cve' => 'CVE-2022-42003', 'severity' => 'high', 'cvss' => 7.5,
        'ecosystem' => 'MAVEN', 'package_name' => 'com.fasterxml.jackson.core:jackson-databind', 'summary' => 'Maven group:artifact'],
    ['alert_number' => 9, 'ghsa' => 'GHSA-cccc-ffff-gggg', 'cve' => 'CVE-2024-99999', 'severity' => 'high', 'cvss' => 7.0,
        'ecosystem' => 'NPM', 'package_name' => 'left-pad', 'summary' => 'no such component'],
    ['alert_number' => 10, 'ghsa' => 'not-an-id', 'cve' => 'nope', 'severity' => 'high', 'cvss' => 7.0,
        'ecosystem' => 'NPM', 'package_name' => '@babel/core', 'summary' => 'unusable id'],
];

// ---- components ----
$comps = P::components($spdx);
$refs = array_column($comps, 'bom-ref');
check('the described package (the repository) is not a component', !in_array('pkg:github/example-org/app-one@main', $refs, true));
check('the other packages are components, sorted by bom-ref', $refs === [
    'SPDXRef-no-purl', 'SPDXRef-npm-babel-core-dup', 'pkg:githubactions/actions/checkout@4.%2A.%2A',
    'pkg:maven/com.fasterxml.jackson.core/jackson-databind@2.13.0', 'pkg:npm/%40babel/core@7.22.0', 'pkg:pypi/django@4.2.0',
    'pkg:pypi/zope.interface@6.0',
]);
$byRef = array_column($comps, null, 'bom-ref');
check('bom-ref falls back to the SPDXID without a purl', $byRef['SPDXRef-no-purl']['purl'] === '');
check('a second package with the same purl gets its SPDXID as bom-ref', $byRef['SPDXRef-npm-babel-core-dup']['purl'] === 'pkg:npm/%40babel/core@7.22.0');
check('licence: licenseConcluded', $byRef['pkg:npm/%40babel/core@7.22.0']['license'] === 'MIT');
check('licence: NOASSERTION falls back to licenseDeclared', $byRef['pkg:pypi/django@4.2.0']['license'] === 'BSD-3-Clause');
check('licence: NOASSERTION alone is dropped', $byRef['pkg:maven/com.fasterxml.jackson.core/jackson-databind@2.13.0']['license'] === '');

// ---- purl ----
check('purl: scoped npm, encoded', P::parsePurl('pkg:npm/%40babel/core@7.22.0') === ['type' => 'npm', 'name' => '@babel/core']);
check('purl: scoped npm, not encoded', P::parsePurl('pkg:npm/@babel/core@7.22.0') === ['type' => 'npm', 'name' => '@babel/core']);
check('purl: scoped npm without version', P::parsePurl('pkg:npm/@babel/core') === ['type' => 'npm', 'name' => '@babel/core']);
check('purl: qualifiers and subpath ignored', P::parsePurl('pkg:maven/g/a@1.0?type=jar#x') === ['type' => 'maven', 'name' => 'g/a']);
check('purl: golang path kept', P::parsePurl('pkg:golang/github.com/x/y@v1.2.3') === ['type' => 'golang', 'name' => 'github.com/x/y']);
check('purl: not a purl', P::parsePurl('npm:@babel/core') === null && P::parsePurl('pkg:npm') === null);
check('PyPI names: case, "_" and "." alike', P::normalName('pypi', 'Zope_Interface') === P::normalName('pypi', 'zope.interface'));
check('npm names keep "." and "_"', P::normalName('npm', 'a.b') !== P::normalName('npm', 'a_b'));
check('affects: Maven group:artifact', P::affected($comps, 'MAVEN', 'com.fasterxml.jackson.core:jackson-databind')
    === ['pkg:maven/com.fasterxml.jackson.core/jackson-databind@2.13.0']);
check('affects: every version of the package (both @babel/core entries)', P::affected($comps, 'NPM', '@babel/core')
    === ['SPDXRef-npm-babel-core-dup', 'pkg:npm/%40babel/core@7.22.0']);
check('affects: GitHub Actions', P::affected($comps, 'ACTIONS', 'actions/checkout') === ['pkg:githubactions/actions/checkout@4.%2A.%2A']);
check('affects: unknown ecosystem matches nothing', P::affected($comps, 'COBOL', 'x') === []);
check('affects: another type with the same name does not match', P::affected($comps, 'COMPOSER', 'django') === []);

// ---- ids and url ----
check('id: the CVE when there is one', P::vulnerabilityId(['cve' => 'cve-2023-45133', 'ghsa' => 'GHSA-67hx-6x53-jw92']) === 'CVE-2023-45133');
check('id: else the GHSA id', P::vulnerabilityId(['cve' => '', 'ghsa' => 'GHSA-qrvw-cx5g-wf47']) === 'GHSA-qrvw-cx5g-wf47');
check('id: neither usable', P::vulnerabilityId(['cve' => 'x', 'ghsa' => 'GHSA-0000-0000-0000']) === '');
$grcIdRegex = '/^[A-Za-z][A-Za-z0-9]{1,15}-[A-Za-z0-9][A-Za-z0-9._:-]{2,46}$/';   // grcmanager 2.110.0 SbomParser
check('a GHSA id passes grcmanager\'s id rule', preg_match($grcIdRegex, 'GHSA-qrvw-cx5g-wf47') === 1);
check('alert url built from the repository address', P::alertUrl('https://github.com/example-org/app-one/', 7) === 'https://github.com/example-org/app-one/security/dependabot/7');
check('alert url: http or an odd address gives none', P::alertUrl('http://github.com/o/r', 7) === '' && P::alertUrl('https://github.com/o/r/x"y', 7) === '' && P::alertUrl('https://github.com/o/r', 0) === '');

// ---- document ----
$d = P::document($spdxJson, $alerts, 'example-org/app-one', 'v1.4.0', 'https://github.com/example-org/app-one');
check('document built', $d['error'] === '');
$doc = json_decode($d['json'], true);
check('CycloneDX 1.5', $doc['bomFormat'] === 'CycloneDX' && $doc['specVersion'] === '1.5');
check('metadata component = repository and release tag', $doc['metadata']['component']['name'] === 'example-org/app-one' && $doc['metadata']['component']['version'] === 'v1.4.0');
check('7 components', $d['components'] === 7 && count($doc['components']) === 7);
check('no serialNumber, no timestamp', !isset($doc['serialNumber']) && !isset($doc['metadata']['timestamp']));
check('NEVER an analysis object', !str_contains($d['json'], '"analysis"'));
$vulns = array_column($doc['vulnerabilities'], null, 'id');
check('one entry per advisory: 4 matched (2 alerts of one CVE merged)', array_keys($vulns) === ['CVE-2022-42003', 'CVE-2023-45133', 'GHSA-2222-3333-4444', 'GHSA-qrvw-cx5g-wf47']);
check('merged advisory: highest score, most severe, first alert\'s url and summary (tags stripped)',
    $vulns['CVE-2023-45133']['ratings'] === [['score' => 9.3, 'severity' => 'critical']]
    && $vulns['CVE-2023-45133']['source']['url'] === 'https://github.com/example-org/app-one/security/dependabot/3'
    && $vulns['CVE-2023-45133']['description'] === 'first alert of the same advisory');
check('moderate becomes medium; no score when GitHub gave none', $vulns['GHSA-qrvw-cx5g-wf47']['ratings'] === [['severity' => 'medium']]);
check('affects refer to component bom-refs', $vulns['CVE-2023-45133']['affects'] === [['ref' => 'SPDXRef-npm-babel-core-dup'], ['ref' => 'pkg:npm/%40babel/core@7.22.0']]);
$allRefs = array_flip(array_column($doc['components'], 'bom-ref'));
$dangling = 0;
foreach ($doc['vulnerabilities'] as $v) {
    foreach ($v['affects'] as $a) {
        $dangling += isset($allRefs[$a['ref']]) ? 0 : 1;
    }
}
check('every affects ref exists', $dangling === 0);
check('unmatched alert listed, not in the document', $d['unmatched'] === ['CVE-2024-99999'] && !isset($vulns['CVE-2024-99999']));
check('an alert with no usable id is left out', $d['vulnerabilities'] === 4);
$d2 = P::document($spdxJson, array_reverse($alerts), 'example-org/app-one', 'v1.4.0', 'https://github.com/example-org/app-one');
$spdxShuffled = $spdx;
$spdxShuffled['packages'] = array_reverse($spdxShuffled['packages']);
$d3 = P::document(json_encode($spdxShuffled), $alerts, 'example-org/app-one', 'v1.4.0', 'https://github.com/example-org/app-one');
check('same input, any order: same bytes', $d2['json'] === $d['json'] && $d3['json'] === $d['json']);
check('no alerts: no vulnerabilities key', !str_contains(P::document($spdxJson, [], 'o/r', 'v1', '')['json'], 'vulnerabilities'));
check('not SPDX: error', P::document('{"bomFormat":"CycloneDX"}', [], 'o/r', 'v1', '')['error'] !== '' && P::document('garbage', [], 'o/r', 'v1', '')['error'] !== '');

// ---- plan ----
$repo = ['version_kind' => 'release', 'version_name' => 'v1.4.0', 'full_name' => 'example-org/app-one', 'html_url' => 'https://github.com/example-org/app-one'];
$supply = ['sbom_status' => 'ok', 'sbom_json' => $spdxJson, 'alerts' => $alerts];
// 0.1.4-rc2 (user decision 2026-12-29): a tag is a product version too; its name is the version.
$tagPlan = P::plan(['version_kind' => 'tag', 'version_name' => 'v1.3.9'] + $repo, $supply, null);
check('plan: a tag alone is imported', $tagPlan['action'] === P::IMPORT && $tagPlan['version'] === 'v1.3.9');
check('plan: the tag name is the document version', json_decode($tagPlan['document'], true)['metadata']['component']['version'] === 'v1.3.9');
check('plan: neither release nor tag (none) is skipped', P::plan(['version_kind' => 'none'] + $repo, $supply, null)['action'] === P::NO_RELEASE);
check('plan: an empty kind is skipped', P::plan(['version_kind' => ''] + $repo, $supply, null)['action'] === P::NO_RELEASE);
check('plan: an unknown kind is skipped', P::plan(['version_kind' => 'branch'] + $repo, $supply, null)['action'] === P::NO_RELEASE);
check('hasVersion: tag with a name', P::hasVersion(['version_kind' => 'tag', 'version_name' => 'v1']));
check('hasVersion: tag without a name', !P::hasVersion(['version_kind' => 'tag', 'version_name' => ' ']));
check('plan: no version name', P::plan(['version_name' => ' '] + $repo, $supply, null)['action'] === P::NO_RELEASE);
check('plan: never read', P::plan($repo, null, null)['action'] === P::NO_SBOM);
check('plan: SBOM not ok', P::plan($repo, ['sbom_status' => 'no_access', 'sbom_json' => ''] + $supply, null)['action'] === P::NO_SBOM);
$first = P::plan($repo, $supply, null);
check('plan: first time -> import', $first['action'] === P::IMPORT && $first['version'] === 'v1.4.0' && $first['sha256'] === hash('sha256', $first['document']));
check('plan: same hash -> unchanged', P::plan($repo, $supply, ['sha256' => $first['sha256']])['action'] === P::UNCHANGED);
$changed = $alerts;
$changed[0]['cvss'] = 9.8;
check('plan: a changed alert -> import again', P::plan($repo, ['alerts' => $changed] + $supply, ['sha256' => $first['sha256']])['action'] === P::IMPORT);
$c = P::counts([$first, ['action' => P::UNCHANGED, 'unmatched' => 2], ['action' => P::NO_RELEASE, 'unmatched' => 0]]);
check('counts', $c[P::IMPORT] === 1 && $c[P::UNCHANGED] === 1 && $c[P::NO_RELEASE] === 1 && $c['unmatched'] === 3);
check('file name is header-safe', P::fileName('example-org/app-one', 'v1.4.0 "beta"') === 'example-org-app-one-v1.4.0-beta.cdx.json');

// ---- guards ----
check('product_sbom needs no KRI', in_array('product_sbom', Guards::NO_KRI_SOURCES, true));
check('product_sbom: githubrepos 0.3.0-rc1 tested', Guards::sourceVersions('product_sbom', ['githubrepos' => '0.3.0-rc1'])['ok']);
check('product_sbom: githubrepos 0.2.0 (no SupplyChain) refused', !Guards::sourceVersions('product_sbom', ['githubrepos' => '0.2.0'])['ok']);
check('product_sbom: githubrepos not active -> skipped', !Guards::sourceClasses('product_sbom')['ok']);

done();
