<?php

/**
 * grcbridge - push SAC EOL % and nvd critical-OS-CVE counts into grcmanager KRIs
 * (GLPI plugin suite plugin #14)
 *
 * @author  ICT
 * @license GPL-3.0-or-later
 */

define('PLUGIN_GRCBRIDGE_VERSION', '0.1.0-rc33');
define('PLUGIN_GRCBRIDGE_MIN_GLPI', '11.0.9');
define('PLUGIN_GRCBRIDGE_MAX_GLPI', '11.99.99');

include_once __DIR__ . '/install/install.php';
include_once __DIR__ . '/install/uninstall.php';

function plugin_version_grcbridge()
{
    return [
        'name'         => 'GRC Bridge',
        'version'      => PLUGIN_GRCBRIDGE_VERSION,
        'author'       => 'Teguh DHAMAR',
        'license'      => 'GPL-3.0-or-later',
        'homepage'     => '',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_GRCBRIDGE_MIN_GLPI,
                'max' => PLUGIN_GRCBRIDGE_MAX_GLPI,
            ],
        ],
    ];
}

function plugin_grcbridge_check_prerequisites()
{
    return true; // version gate handled by 'requirements'
}

function plugin_grcbridge_check_config()
{
    return true;
}

function plugin_init_grcbridge(): void
{
    global $PLUGIN_HOOKS;

    // GLPI 11's CheckCsrfListener validates + consumes CSRF tokens before a
    // legacy front file runs - never call Session::checkCSRF() ourselves.
    $PLUGIN_HOOKS['csrf_compliant']['grcbridge'] = true;

    // Shared suite config tab in Setup (hub §5 contract).
    // An older revision loaded by another plugin may lack these members; never fatal.
    // r8: the loader picks the newest active copy of the class, not the first one loaded.
    require_once __DIR__ . '/lib/berkahsuite/load.php';
    \GlpiPlugin\Berkahsuite\load('ConfigTab', __DIR__);
    if (method_exists(\GlpiPlugin\Berkahsuite\ConfigTab::class, 'register')
        && defined(\GlpiPlugin\Berkahsuite\ConfigTab::class . '::HOOK')) {
        \GlpiPlugin\Berkahsuite\ConfigTab::register();
        $PLUGIN_HOOKS[\GlpiPlugin\Berkahsuite\ConfigTab::HOOK]['grcbridge']
            = \GlpiPlugin\Grcbridge\ConfigSection::class . '::section';
    }

    // Wrench in Setup > Plugins: delegates to the shared Setup > ICT Tools page (falls back if its revision is old).
    $PLUGIN_HOOKS['config_page']['grcbridge'] = 'front/settings.php?section=grcbridge';

    // Rights tab on Setup > Profiles: the settings right is assignable from the UI.
    Plugin::registerClass(\GlpiPlugin\Grcbridge\Profile::class, ['addtabon' => 'Profile']);

    // Cron task registered in plugin_grcbridge_install(); nothing needed here.
}
