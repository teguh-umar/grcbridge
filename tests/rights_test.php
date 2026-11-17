<?php
// tests/rights_test.php: RightDefinition feeds the Profile tab (Setup > Profiles), offline.
require __DIR__ . '/bootstrap.php';
if (!function_exists('__')) {
    function __($s, $d = '') { return $s; }   // GLPI translation stub
}
require GRCBRIDGE_ROOT . '/src/RightDefinition.php';

use GlpiPlugin\Grcbridge\RightDefinition;

check('RT-1 one right, plugin_grcbridge_config', RightDefinition::names() === ['plugin_grcbridge_config']);
check('RT-2 mask is READ and UPDATE only', RightDefinition::ALL[RightDefinition::CONFIG] === (READ | UPDATE));
$m = RightDefinition::rightsMatrix(RightDefinition::CONFIG);
check('RT-3 matrix offers READ and UPDATE, nothing else', array_keys($m) === [READ, UPDATE]);
check('RT-4 unknown right has an empty matrix', RightDefinition::rightsMatrix('plugin_other') === []);
check('RT-5 every matrix column is inside the mask', array_reduce(array_keys($m), static fn($c, $b) => $c | $b, 0) === RightDefinition::ALL[RightDefinition::CONFIG]);

done();
