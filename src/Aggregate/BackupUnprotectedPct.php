<?php
// src/Aggregate/BackupUnprotectedPct.php
//
// backup_unprotected_pct = % of mandatory-backup Computers that have no current backup.
//   mandatory  = backupinfo's own policy (Policy::mandatoryIds(), "Wajib Backup" field or manual list)
//   protected  = a matched backup object inside its RPO (backupinfo's Status::of(), same rule as its
//                Coverage page); expired + none = not protected.
// Not limited to the viewer's entities (the bridge runs without a user): all non-deleted,
// non-template Computers on the policy list. Higher is worse.
//
// Pure core: calculate() takes the four coverage counts. read() only calls backupinfo's public
// API (Policy, DbObjectStore, Rpo) and SELECTs glpi_computers; nothing is written.
namespace GlpiPlugin\Grcbridge\Aggregate;

final class BackupUnprotectedPct
{
    /**
     * PURE.
     *
     * @param array{mandatory:int,protected:int,expired:int,none:int} $counts
     * @return array{value: float|null, mandatory: int, protected: int, expired: int, none: int, message: string}
     *         value is null when nothing is mandatory (do not write).
     */
    public static function calculate(array $counts): array
    {
        $mandatory = (int) ($counts['mandatory'] ?? 0);
        $protected = (int) ($counts['protected'] ?? 0);
        $expired   = (int) ($counts['expired'] ?? 0);
        $none      = (int) ($counts['none'] ?? 0);

        if ($mandatory <= 0) {
            return ['value' => null, 'mandatory' => 0, 'protected' => 0, 'expired' => 0, 'none' => 0,
                'message' => 'no mandatory-backup computers (policy list empty); not written'];
        }

        $value = round((($mandatory - $protected) / $mandatory) * 100, 2);

        return [
            'value'     => $value,
            'mandatory' => $mandatory,
            'protected' => $protected,
            'expired'   => $expired,
            'none'      => $none,
            'message'   => sprintf('%.2f%% of %d mandatory computers not protected (expired %d, no backup %d)',
                $value, $mandatory, $expired, $none),
        ];
    }

    /**
     * Reader (staging-tested): backupinfo's own coverage numbers, without the session entity filter.
     *
     * @return array{mandatory:int,protected:int,expired:int,none:int}
     */
    public static function read(): array
    {
        global $DB;

        $policy = \GlpiPlugin\Backupinfo\Policy::fromConfig();

        $visible = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $policy->mandatoryIds()))), 500) as $chunk) {
            foreach ($DB->request([
                'SELECT' => ['id'],
                'FROM'   => 'glpi_computers',
                'WHERE'  => ['id' => $chunk, 'is_deleted' => 0, 'is_template' => 0],
            ]) as $row) {
                $visible[] = (int) $row['id'];
            }
        }

        $objects = \GlpiPlugin\Backupinfo\Policy::groupByItem((new \GlpiPlugin\Backupinfo\Sync\DbObjectStore())->matched());

        return \GlpiPlugin\Backupinfo\Policy::countCoverage(
            $visible,
            $objects,
            \GlpiPlugin\Backupinfo\Rpo::fromConfig(),
            time()
        );
    }
}
