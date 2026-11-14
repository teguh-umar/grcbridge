<?php

use GlpiPlugin\Grcbridge\Cron;
use GlpiPlugin\Grcbridge\RightDefinition;

/**
 * Install hook: create the mappings table, grant the config right to Super-Admin,
 * register the PushKri cron task. Idempotent: safe on every install/upgrade.
 *
 * @return bool
 */
function plugin_grcbridge_install()
{
    global $DB;

    $charset   = DBConnection::getDefaultCharset();
    $collation = DBConnection::getDefaultCollation();

    $table = 'glpi_plugin_grcbridge_mappings';
    if (!$DB->tableExists($table)) {
        $DB->doQuery("CREATE TABLE `$table` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `source` VARCHAR(32) NOT NULL DEFAULT '',
            `kri_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `is_active` TINYINT NOT NULL DEFAULT 0,
            `last_run` DATETIME NULL DEFAULT NULL,
            `last_status` VARCHAR(16) NULL DEFAULT NULL,
            `last_value` DECIMAL(12,2) NULL DEFAULT NULL,
            `last_message` VARCHAR(255) NULL DEFAULT NULL,
            `date_creation` TIMESTAMP NULL DEFAULT NULL,
            `date_mod` TIMESTAMP NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `source` (`source`)
        ) ENGINE=InnoDB DEFAULT CHARSET=$charset COLLATE=$collation");

        // Seed the two mapping rows, inactive and unmapped.
        $DB->insert($table, [
            'source'       => 'sac_eol_pct',
            'kri_id'       => 0,
            'is_active'    => 0,
            'date_creation' => date('Y-m-d H:i:s'),
            'date_mod'     => date('Y-m-d H:i:s'),
        ]);
        $DB->insert($table, [
            'source'       => 'nvd_critical_os',
            'kri_id'       => 0,
            'is_active'    => 0,
            'date_creation' => date('Y-m-d H:i:s'),
            'date_mod'     => date('Y-m-d H:i:s'),
        ]);
    }

    // Register the config right; Super-Admin gets full rights on install.
    $new_rights = array_values(array_diff(
        RightDefinition::names(),
        array_keys(ProfileRight::getAllPossibleRights())
    ));
    if ($new_rights !== []) {
        ProfileRight::addProfileRights($new_rights);
    }
    foreach ((new Profile())->find() as $p) {
        $rights = [];
        foreach ($new_rights as $right) {
            $rights[$right] = $p['name'] === 'Super-Admin'
                ? READ | UPDATE | CREATE | PURGE
                : 0;
        }
        if ($new_rights !== []) {
            ProfileRight::updateProfileRights((int) $p['id'], $rights);
        }
    }

    // Daily cron task, external mode (no console command).
    CronTask::register(Cron::class, 'PushKri', DAY_TIMESTAMP, [
        'mode'    => CronTask::MODE_EXTERNAL,
        'state'   => CronTask::STATE_WAITING,
        'comment' => 'Push SAC EOL % and nvd critical OS CVE aggregates into grcmanager KRIs',
    ]);

    return true;
}

/**
 * Uninstall hook: keep the mappings table (it is never dropped on uninstall),
 * only remove the config right.
 *
 * @return bool
 */
function plugin_grcbridge_uninstall()
{
    foreach (\GlpiPlugin\Grcbridge\RightDefinition::names() as $right) {
        ProfileRight::deleteProfileRights([$right]);
    }

    return true;
}
