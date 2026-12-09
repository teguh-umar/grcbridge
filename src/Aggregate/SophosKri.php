<?php
// src/Aggregate/SophosKri.php
//
// Three one-way KRIs from sophosinfo's read-only Api (contract v1), all "higher is worse":
//   sophos_uncovered_pct = computers_without_sophos / (linked + computers_without_sophos)
//   sophos_unhealthy_pct = (health.suspicious + health.bad) / linked
//   sophos_stale_pct     = stale / linked
// Counts only: sophosinfo returns no hostname, IP, user or Sophos id.
//
// Pure core: calculate() takes the Api summary. read() only calls the Api and SELECTs
// glpi_entities (all entities: the bridge runs without a user); nothing is written.
namespace GlpiPlugin\Grcbridge\Aggregate;

final class SophosKri
{
    public const METRICS = ['sophos_uncovered_pct', 'sophos_unhealthy_pct', 'sophos_stale_pct'];

    /** Data older than this is "not current": a stale number is worse than none. */
    public const MAX_AGE_HOURS = 48;

    /**
     * PURE.
     *
     * @param array<string,mixed> $summary Api::coverageSummary() result
     * @return array{value: float|null, message: string} value is null when nothing is written
     */
    public static function calculate(string $metric, array $summary, int $now): array
    {
        if (!in_array($metric, self::METRICS, true)) {
            return self::skip(sprintf('unknown metric %s', $metric));
        }
        $stale = self::notCurrent($summary, $now);
        if ($stale !== null) {
            return self::skip($stale);
        }
        $syncedAt = (string) $summary['synced_at'];

        $linked = max(0, (int) ($summary['linked'] ?? 0));
        $without = max(0, (int) ($summary['computers_without_sophos'] ?? 0));
        $health  = (array) ($summary['health'] ?? []);

        if ($metric === 'sophos_uncovered_pct') {
            $den = $linked + $without;
            if ($den <= 0) {
                return self::skip('no computers in scope; not written');
            }
            $num = $without;
            $what = sprintf('%d of %d computers without Sophos', $without, $den);
            // sophosinfo REVISION 3: excepted Computers are already out of `without`; name them.
            $excepted = max(0, (int) ($summary['computers_excepted'] ?? 0));
            if ($excepted > 0) {
                $what .= sprintf(', %d excepted', $excepted);
            }
        } else {
            if ($linked <= 0) {
                return self::skip('no computer linked to Sophos; not written');
            }
            if ($metric === 'sophos_unhealthy_pct') {
                $num = max(0, (int) ($health['suspicious'] ?? 0)) + max(0, (int) ($health['bad'] ?? 0));
                $what = sprintf('%d of %d linked computers suspicious or bad', $num, $linked);
            } else {
                $num = max(0, (int) ($summary['stale'] ?? 0));
                $what = sprintf('%d of %d linked computers not seen for %d days', $num, $linked,
                    (int) ($summary['stale_days'] ?? 0));
            }
            $den = $linked;
        }

        $value = round(min($num, $den) / $den * 100, 2);

        return ['value' => $value, 'message' => sprintf('%.2f%%: %s (synced %s)', $value, $what, $syncedAt)];
    }

    /**
     * PURE. Why sophosinfo data must not be used, or null when it is current. Shared by every
     * sophosinfo-fed source: a stale or failed sync is never turned into a number.
     *
     * @param array<string,mixed> $summary any sophosinfo Api result carrying sync_ok / synced_at
     */
    public static function notCurrent(array $summary, int $now): ?string
    {
        if (empty($summary['sync_ok'])) {
            return 'sophosinfo data not current (last sync failed or no connection); not written';
        }
        $syncedAt = (string) ($summary['synced_at'] ?? '');
        $ts = $syncedAt === '' ? false : strtotime($syncedAt);
        if ($ts === false) {
            return 'sophosinfo data not current (no sync time); not written';
        }
        if ($now - $ts > self::MAX_AGE_HOURS * 3600) {
            return sprintf('sophosinfo data not current (synced %s, older than %d h); not written',
                $syncedAt, self::MAX_AGE_HOURS);
        }

        return null;
    }

    /**
     * Reader (staging-tested): sophosinfo's own summary over all entities.
     *
     * @return array<string,mixed>
     */
    public static function read(): array
    {
        return (array) \GlpiPlugin\Sophosinfo\Api::coverageSummary(self::allEntityIds(), 'all');
    }

    /** @return list<int> every entity id (the bridge runs without a user, so no session scope) */
    public static function allEntityIds(): array
    {
        global $DB;

        $ids = [];
        foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_entities']) as $row) {
            $ids[] = (int) $row['id'];
        }

        return $ids;
    }

    /** @return array{value: null, message: string} */
    private static function skip(string $message): array
    {
        return ['value' => null, 'message' => $message];
    }
}
