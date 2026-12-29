<?php
// tests/github_source_test.php - githubrepos read through its public Api (0.1.4), offline. Synthetic data only.
require __DIR__ . '/bootstrap.php';
require GRCBRIDGE_ROOT . '/src/Guards.php';
require_once GRCBRIDGE_ROOT . '/src/GithubSource.php';
require_once GRCBRIDGE_ROOT . '/src/GrcContract.php';
require_once GRCBRIDGE_ROOT . '/src/SourceContract.php';
require GRCBRIDGE_ROOT . '/src/Aggregate/CodeRepositoryPlan.php';
require GRCBRIDGE_ROOT . '/src/Aggregate/ProductSbomPlan.php';

use GlpiPlugin\Grcbridge\Aggregate\CodeRepositoryPlan;
use GlpiPlugin\Grcbridge\Aggregate\ProductSbomPlan;
use GlpiPlugin\Grcbridge\GithubSource as G;
use GlpiPlugin\Grcbridge\Guards;

// Fake Api classes (namespace FakeGh), standing in for GlpiPlugin\Githubrepos\Api.
eval('namespace FakeGh;
final class ApiGood { public static function links(): array { return []; } public static function repository(int $id): ?array { return null; } public static function supplyChain(int $id): array { return []; } }
final class ApiNoSupply { public static function links(): array { return []; } public static function repository(int $id): ?array { return null; } }
final class ApiNotStatic { public function links(): array { return []; } public static function repository(int $id): ?array { return null; } public static function supplyChain(int $id): array { return []; } }
final class ApiPrivate { private static function links(): array { return []; } public static function repository(int $id): ?array { return null; } public static function supplyChain(int $id): array { return []; } }
');

// ---- apiRevision: no githubrepos loaded offline ----
check('apiRevision is 0 without githubrepos', G::apiRevision() === 0);

// ---- checkMethods ----
check('code_repository methods ok on a full Api', G::checkMethods('code_repository', '\\FakeGh\\ApiGood')['ok']);
check('product_sbom methods ok on a full Api', G::checkMethods('product_sbom', '\\FakeGh\\ApiGood')['ok']);
check('cve_tickets methods ok on a full Api', G::checkMethods('cve_tickets', '\\FakeGh\\ApiGood')['ok']);
$r = G::checkMethods('cve_tickets', '\\FakeGh\\ApiNoSupply');
check('cve_tickets refused without supplyChain()', !$r['ok'] && $r['reason'] === 'githubrepos Api::supplyChain() missing');
check('code_repository needs no supplyChain()', G::checkMethods('code_repository', '\\FakeGh\\ApiNoSupply')['ok']);
$r = G::checkMethods('product_sbom', '\\FakeGh\\ApiNoSupply');
check('product_sbom refused without supplyChain()', !$r['ok'] && $r['reason'] === 'githubrepos Api::supplyChain() missing');
$r = G::checkMethods('code_repository', '\\FakeGh\\ApiNotStatic');
check('a non-static links() is refused', !$r['ok'] && str_contains($r['reason'], 'links() is not public static'));
$r = G::checkMethods('product_sbom', '\\FakeGh\\ApiPrivate');
check('a private links() is refused', !$r['ok'] && str_contains($r['reason'], 'links()'));
check('a missing Api class is refused', !G::checkMethods('code_repository', '\\FakeGh\\Nothing')['ok']);
check('an unknown source asks for no method', G::checkMethods('sac_eol_pct', '\\FakeGh\\Nothing')['ok']);

// ---- codeLinks: only links a person made, earliest link row ----
$apiLinks = [
    ['appliances_id' => 10, 'repos_id' => 100, 'connection_id' => 1, 'how' => 'confirmed', 'map_id' => 7],
    ['appliances_id' => 10, 'repos_id' => 101, 'connection_id' => 1, 'how' => 'both', 'map_id' => 3],
    ['appliances_id' => 10, 'repos_id' => 102, 'connection_id' => 1, 'how' => 'url', 'map_id' => null],
    ['appliances_id' => 11, 'repos_id' => 103, 'connection_id' => 1, 'how' => 'topic', 'map_id' => null],
    ['appliances_id' => 12, 'repos_id' => 104, 'connection_id' => 2, 'how' => 'confirmed', 'map_id' => null],
    ['appliances_id' => 13, 'repos_id' => 105, 'connection_id' => 2, 'how' => 'rejected', 'map_id' => 9],
];
$code = G::codeLinks($apiLinks);
check('codeLinks keeps confirmed and both only', count($code) === 2);
check('codeLinks uses map_id as the link id', $code[0] === ['id' => 7, 'appliances_id' => 10, 'repos_id' => 100]
    && $code[1] === ['id' => 3, 'appliances_id' => 10, 'repos_id' => 101]);
check('codeLinks leaves out url and topic links', !in_array(102, array_column($code, 'repos_id'), true)
    && !in_array(103, array_column($code, 'repos_id'), true));
check('codeLinks leaves out a confirmed link without a link row', !in_array(104, array_column($code, 'repos_id'), true));
check('codeLinks leaves out an unknown way', !in_array(105, array_column($code, 'repos_id'), true));
check('codeLinks of nothing is nothing', G::codeLinks([]) === []);

// The plan then takes the earliest link row first (map_id 3 = repository 101), as with RepoMap::links().
$repos = [100 => ['html_url' => 'https://github.com/example-org/app-one', 'full_name' => 'example-org/app-one'],
    101 => ['html_url' => 'https://github.com/example-org/app-two', 'full_name' => 'example-org/app-two']];
$plan = CodeRepositoryPlan::plan($code, $repos, [], []);
check('plan: earliest link row is the first repository', $plan[10]['repos_id'] === 101 && $plan[10]['candidates'] === [101, 100]);
check('plan: a missing sheet is created', $plan[10]['action'] === CodeRepositoryPlan::CREATE);

// ---- supplyForPlan: found = false is "never read", as SupplyChain::forRepo() null ----
check('supplyForPlan: not found -> null', G::supplyForPlan(['ok' => true, 'found' => false, 'sbom_status' => '']) === null);
$s = ['ok' => true, 'found' => true, 'sbom_status' => 'no_access', 'sbom_json' => '', 'alerts' => []];
check('supplyForPlan: found -> the answer', G::supplyForPlan($s) === $s);
$p = ProductSbomPlan::plan(['version_kind' => 'release', 'version_name' => 'v1.0.0', 'full_name' => 'example-org/app-one'],
    G::supplyForPlan(['ok' => true, 'found' => false]), null);
check('plan: not found -> no SBOM (never read)', $p['action'] === ProductSbomPlan::NO_SBOM && str_contains($p['reason'], 'never read'));
$p = ProductSbomPlan::plan(['version_kind' => 'release', 'version_name' => 'v1.0.0', 'full_name' => 'example-org/app-one'], $s, null);
check('plan: no_access -> no SBOM with the state', $p['action'] === ProductSbomPlan::NO_SBOM && str_contains($p['reason'], 'no_access'));
$p = ProductSbomPlan::plan(['version_kind' => 'none', 'version_name' => '', 'full_name' => 'example-org/app-one'], $s, null);
check('plan: Api version_kind none -> no release', $p['action'] === ProductSbomPlan::NO_RELEASE);

// ---- GR-6: the Api revision opens both sources, whatever the version ----
foreach (['code_repository', 'product_sbom'] as $src) {
    check("$src: Api revision 1 accepts 0.3.0-rc3", Guards::sourceVersions($src, ['githubrepos' => '0.3.0-rc3'], 0, 0, 1)['ok']);
    check("$src: Api revision 1 accepts 0.4.0", Guards::sourceVersions($src, ['githubrepos' => '0.4.0'], 0, 0, 1)['ok']);
    check("$src: no Api, 0.3.0-rc2 refused", !Guards::sourceVersions($src, ['githubrepos' => '0.3.0-rc2'])['ok']);
    check("$src: backupinfo/sophosinfo revisions do not open it", !Guards::sourceVersions($src, ['githubrepos' => '0.3.0-rc2'], 9, 9, 0)['ok']);
}
check('code_repository: no Api, 0.2.0 still tested', Guards::sourceVersions('code_repository', ['githubrepos' => '0.2.0'])['ok']);
check('product_sbom: no Api, 0.3.0-rc1 still tested', Guards::sourceVersions('product_sbom', ['githubrepos' => '0.3.0-rc1'])['ok']);
check('the githubrepos revision opens no other source', !Guards::sourceVersions('sac_eol_pct', ['sac' => '1.0.0', 'riskregister' => '2.3.3'], 0, 0, 1)['ok']);

done();
