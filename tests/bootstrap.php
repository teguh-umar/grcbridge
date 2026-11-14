<?php
// tests/bootstrap.php
define('GRCBRIDGE_ROOT', dirname(__DIR__));

// Offline sandbox has no GLPI core. These shims let the plugin's source files
// load for pure-logic tests; they are never loaded by the plugin at runtime.
if (!class_exists('CommonGLPI', false)) {
    class CommonGLPI
    {
    }
}
if (!class_exists('Profile', false)) {
    class Profile
    {
        public function find(): array
        {
            return [];
        }
    }
}
if (!class_exists('Plugin', false)) {
    class Plugin
    {
        public static function isPluginActive(string $plugin): bool
        {
            return false;
        }
        public static function getInfo(string $plugin): ?array
        {
            return null;
        }
        public static function getWebDir(string $plugin): string
        {
            return '/plugins/' . $plugin;
        }
        public static function getPhpDir(string $plugin): ?string
        {
            return null;
        }
    }
}
if (!class_exists('PluginRight', false)) {
    class PluginRight
    {
        public static function getAllPossibleRights(): array
        {
            return [];
        }
    }
}
if (!defined('READ')) {
    define('READ', 1);
}
if (!defined('UPDATE')) {
    define('UPDATE', 2);
}
if (!defined('CREATE')) {
    define('CREATE', 4);
}
if (!defined('PURGE')) {
    define('PURGE', 8);
}
if (!defined('DAY_TIMESTAMP')) {
    define('DAY_TIMESTAMP', 86400);
}

$GLOBALS['__checks_total'] = 0;
$GLOBALS['__checks_failed'] = 0;

function check(string $label, bool $pass): void
{
    $GLOBALS['__checks_total']++;
    if ($pass) {
        echo "PASS $label\n";
    } else {
        $GLOBALS['__checks_failed']++;
        echo "FAIL $label\n";
    }
}

function done(): void
{
    $total = $GLOBALS['__checks_total'];
    $failed = $GLOBALS['__checks_failed'];
    echo ($failed === 0 ? 'SUITES OK' : 'SUITES FAILED') . " ({$total} checks, {$failed} failed)\n";
    exit($failed === 0 ? 0 : 1);
}
