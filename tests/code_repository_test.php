<?php
// tests/code_repository_test.php - code_repository (0.1.0-rc29), pure planner, offline.
// Owner decisions 2026-12-15: empty addresses only, written without http(s)://, first repository or the
// admin's choice, a missing sheet is created.
require __DIR__ . '/bootstrap.php';
require GRCBRIDGE_ROOT . '/src/Aggregate/CodeRepositoryPlan.php';

use GlpiPlugin\Grcbridge\Aggregate\CodeRepositoryPlan as P;

// ---- sshAddress: GitHub web address -> git@host:owner/repo.git ----
check('github.com address', P::sshAddress('https://github.com/acme/app') === 'git@github.com:acme/app.git');
check('trailing slash and .git tolerated', P::sshAddress('https://github.com/acme/app.git/') === 'git@github.com:acme/app.git');
check('GitHub Enterprise host kept, lower-cased', P::sshAddress('https://GHE.example.org/team/svc') === 'git@ghe.example.org:team/svc.git');
check('dots, dashes and underscores kept', P::sshAddress('https://github.com/a-b_c/x.y-z') === 'git@github.com:a-b_c/x.y-z.git');
check('no http(s):// in the written address', !str_contains((string) P::sshAddress('https://github.com/acme/app'), '://'));
check('ssh scheme refused', P::sshAddress('ssh://git@github.com/acme/app') === null);
check('a page inside the repository refused', P::sshAddress('https://github.com/acme/app/tree/main') === null);
check('owner only refused', P::sshAddress('https://github.com/acme') === null);
check('credentials refused', P::sshAddress('https://u:p@github.com/acme/app') === null);
check('port refused', P::sshAddress('https://github.com:8443/acme/app') === null);
check('quote or space in a segment refused', P::sshAddress('https://github.com/acme/a"pp') === null && P::sshAddress('https://github.com/ac me/app') === null);
check('dot-dot segment refused', P::sshAddress('https://github.com/../app') === null);
check('empty refused', P::sshAddress('') === null);
check('over 255 characters refused', P::sshAddress('https://github.com/' . str_repeat('a', 100) . '/' . str_repeat('b', 100) . '.' . str_repeat('c', 60)) === null);

// ---- identity: every form grcmanager accepts compares equal ----
$id = 'github.com/acme/app';
check('identity of the ssh short form', P::identity('git@github.com:acme/app.git') === $id);
check('identity of https with .git', P::identity('https://github.com/acme/app.git') === $id);
check('identity of ssh:// with port', P::identity('ssh://git@github.com:22/acme/app') === $id);
check('identity is case-insensitive', P::identity('https://GitHub.com/ACME/App') === $id);
check('identity of an unreadable address is null', P::identity('not an address') === null);

// ---- plan ----
$repos = [
    10 => ['html_url' => 'https://github.com/acme/app', 'full_name' => 'acme/app'],
    11 => ['html_url' => 'https://github.com/acme/api', 'full_name' => 'acme/api'],
    12 => ['html_url' => 'https://github.com/acme/web', 'full_name' => 'acme/web'],
    13 => ['html_url' => 'https://github.com/acme/app/tree/main', 'full_name' => 'acme/broken'],
];
$links = [
    ['id' => 5, 'appliances_id' => 1, 'repos_id' => 10],   // one repo, sheet with empty address -> fill
    ['id' => 6, 'appliances_id' => 2, 'repos_id' => 11],   // one repo, no sheet -> create
    ['id' => 9, 'appliances_id' => 3, 'repos_id' => 12],   // two repos: 7 (repo 11) is linked first
    ['id' => 7, 'appliances_id' => 3, 'repos_id' => 11],
    ['id' => 8, 'appliances_id' => 4, 'repos_id' => 10],   // sheet already names it (https form)
    ['id' => 10, 'appliances_id' => 5, 'repos_id' => 10],  // sheet names another repository
    ['id' => 11, 'appliances_id' => 6, 'repos_id' => 13],  // unusable address
    ['id' => 12, 'appliances_id' => 7, 'repos_id' => 99],  // repository row missing: ignored
    ['id' => 13, 'appliances_id' => 8, 'repos_id' => 12],  // two repos, admin chose the second
    ['id' => 14, 'appliances_id' => 8, 'repos_id' => 11],
    ['id' => 15, 'appliances_id' => 9, 'repos_id' => 12],  // admin choice not linked: falls back to first
];
$profiles = [1 => '', 3 => '  ', 4 => 'https://github.com/acme/app.git', 5 => 'git@github.com:acme/other.git', 6 => '', 8 => '', 9 => ''];
$choices = [8 => 11, 9 => 10];
$plan = P::plan($links, $repos, $profiles, $choices);

check('one row per Appliance with a usable link, sorted', array_keys($plan) === [1, 2, 3, 4, 5, 6, 8, 9]);
check('missing repository row is ignored', !isset($plan[7]));
check('empty address on an existing sheet -> fill', $plan[1]['action'] === P::FILL && $plan[1]['address'] === 'git@github.com:acme/app.git');
check('no sheet -> create', $plan[2]['action'] === P::CREATE && $plan[2]['address'] === 'git@github.com:acme/api.git');
check('several repositories -> the first linked (lowest repomap id)', $plan[3]['repos_id'] === 11 && $plan[3]['candidates'] === [11, 12]);
check('whitespace-only address counts as empty', $plan[3]['action'] === P::FILL);
check('same repository in another form -> already', $plan[4]['action'] === P::ALREADY);
check('another repository -> differs, never overwritten', $plan[5]['action'] === P::DIFFERS && $plan[5]['current'] === 'git@github.com:acme/other.git');
check('unusable address -> skip with a reason', $plan[6]['action'] === P::SKIP && $plan[6]['reason'] !== '' && $plan[6]['address'] === '');
check('admin choice wins among the linked repositories', $plan[8]['repos_id'] === 11 && $plan[8]['address'] === 'git@github.com:acme/api.git');
check('a choice that is not linked falls back to the first', $plan[9]['repos_id'] === 12);
check('no write action for already, differs or skip', !in_array($plan[4]['action'], [P::FILL, P::CREATE], true)
    && !in_array($plan[5]['action'], [P::FILL, P::CREATE], true) && !in_array($plan[6]['action'], [P::FILL, P::CREATE], true));
check('plan of nothing is empty', P::plan([], $repos, $profiles, []) === []);

$c = P::counts($plan);
check('counts', $c[P::FILL] === 4 && $c[P::CREATE] === 1 && $c[P::ALREADY] === 1 && $c[P::DIFFERS] === 1 && $c[P::SKIP] === 1 && $c['several'] === 2);

// ---- sheetInput: only the address changes ----
$sheet = ['id' => 4, 'appliances_id' => 1, 'repository_url' => '', 'framework' => 'owasp_asvs', 'sast' => 1, 'comment' => 'keep'];
$input = P::sheetInput($sheet, 'git@github.com:acme/app.git');
check('sheetInput replaces the empty address', $input['repository_url'] === 'git@github.com:acme/app.git');
check('sheetInput keeps every other field', $input['framework'] === 'owasp_asvs' && $input['sast'] === 1 && $input['comment'] === 'keep');
check('sheetInput for a missing sheet holds only the address', P::sheetInput(null, 'git@h:o/r.git') === ['repository_url' => 'git@h:o/r.git']);

done();
