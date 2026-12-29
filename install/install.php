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
            `last_run` TIMESTAMP NULL DEFAULT NULL,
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

    // risk_sync (0.1.0-rc5): link table risk -> grcmanager risk, and its mapping row.
    // Runs on every install/upgrade; both steps are idempotent.
    $links = 'glpi_plugin_grcbridge_risklinks';
    if (!$DB->tableExists($links)) {
        $DB->doQuery("CREATE TABLE `$links` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `riskregister_risks_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `grcmanager_risks_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `source_hash` CHAR(40) NOT NULL DEFAULT '',
            `base_json` TEXT NULL,
            `state` VARCHAR(16) NOT NULL DEFAULT 'active',
            `last_sync` TIMESTAMP NULL DEFAULT NULL,
            `last_message` VARCHAR(255) NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `riskregister_risks_id` (`riskregister_risks_id`),
            KEY `grcmanager_risks_id` (`grcmanager_risks_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=$charset COLLATE=$collation");
    }
    // 0.1.0-rc6: last synced values per link, for the two-way compare. A table made by rc5 lacks it.
    if (!$DB->fieldExists($links, 'base_json', false)) {
        $DB->doQuery("ALTER TABLE `$links` ADD COLUMN `base_json` TEXT NULL AFTER `source_hash`");
    }
    // GLPI 11 logs a "DATETIME fields are discouraged" warning for DATETIME columns (found by CI on
    // GLPI 11.0.13). Tables made by earlier versions still have DATETIME: convert them, once.
    foreach ([$table => 'last_run', $links => 'last_sync'] as $tbl => $col) {
        $fields = $DB->listFields($tbl, false);
        if (isset($fields[$col]) && stripos((string) $fields[$col]['Type'], 'datetime') === 0) {
            $DB->doQuery("ALTER TABLE `$tbl` MODIFY `$col` TIMESTAMP NULL DEFAULT NULL");
        }
    }    // rc7: two more KRI sources, seeded inactive and unmapped (idempotent, also on upgrade).
    foreach (['backup_unprotected_pct', 'drill_overdue_actions'] as $kriSource) {
        if (countElementsInTable($table, ['source' => $kriSource]) === 0) {
            $DB->insert($table, [
                'source' => $kriSource, 'kri_id' => 0, 'is_active' => 0,
                'date_creation' => date('Y-m-d H:i:s'), 'date_mod' => date('Y-m-d H:i:s'),
            ]);
        }
    }
    if (countElementsInTable($table, ['source' => 'risk_sync']) === 0) {
        $DB->insert($table, [
            'source' => 'risk_sync', 'kri_id' => 0, 'is_active' => 0,
            'date_creation' => date('Y-m-d H:i:s'), 'date_mod' => date('Y-m-d H:i:s'),
        ]);
    }
    // 0.1.0-rc16: backup_coverage_push feeds grcmanager's Backup coverage
    // directly (no KRI). Idempotent: seed only when missing.
    if (countElementsInTable($table, ['source' => 'backup_coverage_push']) === 0) {
        $DB->insert($table, [
            'source' => 'backup_coverage_push', 'kri_id' => 0, 'is_active' => 0,
            'date_creation' => date('Y-m-d H:i:s'), 'date_mod' => date('Y-m-d H:i:s'),
        ]);
    }
    // 0.1.0-rc28: backup_report_file writes the daily backup report into grcmanager's evidence folder
    // (no KRI). Idempotent: seed only when missing.
    if (countElementsInTable($table, ['source' => 'backup_report_file']) === 0) {
        $DB->insert($table, [
            'source' => 'backup_report_file', 'kri_id' => 0, 'is_active' => 0,
            'date_creation' => date('Y-m-d H:i:s'), 'date_mod' => date('Y-m-d H:i:s'),
        ]);
    }
    // 0.1.0-rc29: code_repository fills grcmanager's empty "Code repository" from githubrepos (no KRI).
    // Idempotent: seed only when missing, inactive until an admin turns it on.
    if (countElementsInTable($table, ['source' => 'code_repository']) === 0) {
        $DB->insert($table, [
            'source' => 'code_repository', 'kri_id' => 0, 'is_active' => 0,
            'date_creation' => date('Y-m-d H:i:s'), 'date_mod' => date('Y-m-d H:i:s'),
        ]);
    }
    // 0.1.0-rc31: product_sbom imports a CycloneDX SBOM per linked Appliance into grcmanager (no KRI), and remembers
    // each push here (hash, grcmanager SBOM id) so an unchanged document is not imported again.
    $pushes = 'glpi_plugin_grcbridge_sbompushes';
    if (!$DB->tableExists($pushes)) {
        $DB->doQuery("CREATE TABLE `$pushes` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `appliances_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `repos_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `product_version` VARCHAR(100) NOT NULL DEFAULT '',
            `sha256` CHAR(64) NOT NULL DEFAULT '',
            `grc_sboms_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `components` INT UNSIGNED NOT NULL DEFAULT 0,
            `vulnerabilities` INT UNSIGNED NOT NULL DEFAULT 0,
            `unmatched` INT UNSIGNED NOT NULL DEFAULT 0,
            `pushed_at` TIMESTAMP NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `link_version` (`appliances_id`, `repos_id`, `product_version`),
            KEY `grc_sboms_id` (`grc_sboms_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=$charset COLLATE=$collation");
    }
    if (countElementsInTable($table, ['source' => 'product_sbom']) === 0) {
        $DB->insert($table, [
            'source' => 'product_sbom', 'kri_id' => 0, 'is_active' => 0,
            'date_creation' => date('Y-m-d H:i:s'), 'date_mod' => date('Y-m-d H:i:s'),
        ]);
    }
    // 0.1.5: cve_tickets opens GLPI tickets for critical and high Dependabot alerts of linked repositories. One row per
    // (githubrepos repository, vulnerability id) with its current ticket. Seeded inactive; no ticket until a category and
    // a requester group are set.
    $cve = 'glpi_plugin_grcbridge_cvetickets';
    if (!$DB->tableExists($cve)) {
        $DB->doQuery("CREATE TABLE `$cve` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `repos_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `vulnerability_id` VARCHAR(64) NOT NULL DEFAULT '',
            `tickets_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `severity` VARCHAR(16) NOT NULL DEFAULT '',
            `state` VARCHAR(16) NOT NULL DEFAULT 'open',
            `first_seen` TIMESTAMP NULL DEFAULT NULL,
            `last_seen` TIMESTAMP NULL DEFAULT NULL,
            `gone_at` TIMESTAMP NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `repo_vulnerability` (`repos_id`, `vulnerability_id`),
            KEY `tickets_id` (`tickets_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=$charset COLLATE=$collation");
    }
    if (countElementsInTable($table, ['source' => 'cve_tickets']) === 0) {
        $DB->insert($table, [
            'source' => 'cve_tickets', 'kri_id' => 0, 'is_active' => 0,
            'date_creation' => date('Y-m-d H:i:s'), 'date_mod' => date('Y-m-d H:i:s'),
        ]);
    }
    // Unreleased: three sophosinfo KRI sources, seeded inactive and unmapped (idempotent).
    foreach (['sophos_uncovered_pct', 'sophos_unhealthy_pct', 'sophos_stale_pct', 'sophos_open_tickets'] as $kriSource) {
        if (countElementsInTable($table, ['source' => $kriSource]) === 0) {
            $DB->insert($table, [
                'source' => $kriSource, 'kri_id' => 0, 'is_active' => 0,
                'date_creation' => date('Y-m-d H:i:s'), 'date_mod' => date('Y-m-d H:i:s'),
            ]);
        }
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
