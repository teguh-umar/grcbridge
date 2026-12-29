<?php
// tests/aggregate_kri_test.php — pure cores of backup_unprotected_pct and drill_overdue_actions, offline.
require __DIR__ . '/bootstrap.php';
require GRCBRIDGE_ROOT . '/src/Guards.php';
require_once GRCBRIDGE_ROOT . '/src/GithubSource.php';
require_once GRCBRIDGE_ROOT . '/src/GrcContract.php';
require_once GRCBRIDGE_ROOT . '/src/SourceContract.php';
require GRCBRIDGE_ROOT . '/src/Aggregate/BackupUnprotectedPct.php';
require GRCBRIDGE_ROOT . '/src/Aggregate/DrillOverdueActions.php';

use GlpiPlugin\Grcbridge\Aggregate\BackupUnprotectedPct;
use GlpiPlugin\Grcbridge\Aggregate\DrillOverdueActions;
use GlpiPlugin\Grcbridge\Guards;

// ---- backup_unprotected_pct ----
$r = BackupUnprotectedPct::calculate(['mandatory' => 10, 'protected' => 7, 'expired' => 2, 'none' => 1]);
check('backup: 3 of 10 not protected = 30.00', $r['value'] === 30.0 && $r['mandatory'] === 10);
check('backup: message names expired and no-backup counts', str_contains($r['message'], 'expired 2') && str_contains($r['message'], 'no backup 1'));

$r = BackupUnprotectedPct::calculate(['mandatory' => 3, 'protected' => 2, 'expired' => 1, 'none' => 0]);
check('backup: rounds to 2 decimals (33.33)', $r['value'] === 33.33);

$r = BackupUnprotectedPct::calculate(['mandatory' => 4, 'protected' => 4, 'expired' => 0, 'none' => 0]);
check('backup: all protected = 0.00 (a real value, written)', $r['value'] === 0.0);

$r = BackupUnprotectedPct::calculate(['mandatory' => 4, 'protected' => 0, 'expired' => 1, 'none' => 3]);
check('backup: none protected = 100.00', $r['value'] === 100.0);

$r = BackupUnprotectedPct::calculate(['mandatory' => 0, 'protected' => 0, 'expired' => 0, 'none' => 0]);
check('backup: empty policy list = null (never written)', $r['value'] === null && str_contains($r['message'], 'not written'));
check('backup: missing keys are zero', BackupUnprotectedPct::calculate([])['value'] === null);

// ---- drill_overdue_actions ----
$r = DrillOverdueActions::calculate([]);
check('drill: none overdue = 0 (a real value, written)', $r['value'] === 0.0 && $r['actions'] === 0 && $r['message'] === 'no overdue drill actions');

$rows = [
    ['id' => 1, 'plugin_drillreport_drills_id' => 5, 'date_due' => '2026-09-01'],
    ['id' => 2, 'plugin_drillreport_drills_id' => 5, 'date_due' => '2026-08-15'],
    ['id' => 3, 'plugin_drillreport_drills_id' => 9, 'date_due' => '2026-10-30'],
];
$r = DrillOverdueActions::calculate($rows);
check('drill: counts actions', $r['value'] === 3.0 && $r['actions'] === 3);
check('drill: counts distinct drills', $r['drills'] === 2);
check('drill: oldest due date', $r['oldest'] === '2026-08-15');
check('drill: message', str_contains($r['message'], '3 overdue drill actions in 2 drills, oldest due 2026-08-15'));

// ---- guards for the two new sources ----
check('GR-3 backup classes fail offline', !Guards::sourceClasses('backup_unprotected_pct')['ok']);
check('GR-3 drill classes fail offline', !Guards::sourceClasses('drill_overdue_actions')['ok']);
check('GR-6 backupinfo 0.5.1-rc2 and 0.5.1 are tested',
    Guards::sourceVersions('backup_unprotected_pct', ['backupinfo' => '0.5.1-rc2'])['ok']
    && Guards::sourceVersions('backup_unprotected_pct', ['backupinfo' => '0.5.1'])['ok']);
check('GR-6 backupinfo 0.5.2 tested, 0.5.3 not', Guards::sourceVersions('backup_unprotected_pct', ['backupinfo' => '0.5.2'])['ok']
    && !Guards::sourceVersions('backup_unprotected_pct', ['backupinfo' => '0.5.3'])['ok']);
check('GR-6 drillreport 1.0.0 tested, 1.1.0 not',
    Guards::sourceVersions('drill_overdue_actions', ['drillreport' => '1.0.0'])['ok']
    && !Guards::sourceVersions('drill_overdue_actions', ['drillreport' => '1.1.0'])['ok']);
check('GR-6 an unknown version fails', !Guards::sourceVersions('drill_overdue_actions', [])['ok']);

done();
