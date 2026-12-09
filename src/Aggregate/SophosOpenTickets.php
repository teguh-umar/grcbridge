<?php
// src/Aggregate/SophosOpenTickets.php
//
// sophos_open_tickets = number of open tickets sophosinfo opened for Sophos findings
// (one per Computer and finding). Higher is worse. The KRI value comment lists the ticket
// NUMBERS per finding, newest first, nothing else: no names, no Computer ids.
//
// Source: sophosinfo Api::ticketSummary() (contract revision 2). Pure core: calculate()
// and comment() take the Api summary; read() only calls the Api and SELECTs glpi_entities.
namespace GlpiPlugin\Grcbridge\Aggregate;

final class SophosOpenTickets
{
    public const FINDINGS = ['health_bad', 'tamper_off', 'alert_high', 'stale', 'no_package'];

    /** Ids shown per finding before "+N more". */
    public const MAX_IDS_PER_FINDING = 10;

    /**
     * Longest comment the bridge writes, before Writer adds its "grcbridge:" prefix. Well under
     * grcmanager's TEXT column (65,535 bytes): in MySQL strict mode a comment that does not fit
     * makes recordValue() return false and the whole day's value is lost.
     */
    public const MAX_COMMENT_BYTES = 245;

    /**
     * PURE.
     *
     * @param array<string,mixed> $summary Api::ticketSummary() result
     * @return array{value: float|null, message: string} value is null when nothing is written
     */
    public static function calculate(array $summary, int $now): array
    {
        $stale = SophosKri::notCurrent($summary, $now);
        if ($stale !== null) {
            return ['value' => null, 'message' => $stale];
        }
        if ((int) ($summary['revision'] ?? 0) < 2) {
            return ['value' => null, 'message' => 'sophosinfo ticket summary missing or too old; not written'];
        }

        $open  = (array) ($summary['open'] ?? []);
        $total = 0;
        foreach (self::FINDINGS as $f) {
            $total += max(0, (int) ($open[$f] ?? 0));
        }

        return ['value' => (float) $total, 'message' => self::comment($summary)];
    }

    /**
     * PURE. "open Sophos tickets 5 (health_bad 2: #1207 #1201; stale 3: #1204 #1195 #1190)".
     * Counts come from `open`; ids from `tickets` (newest first, any length). When the text
     * would pass MAX_COMMENT_BYTES the per-finding id list is shortened, then dropped.
     *
     * @param array<string,mixed> $summary
     */
    public static function comment(array $summary): string
    {
        $open = (array) ($summary['open'] ?? []);

        $ids = array_fill_keys(self::FINDINGS, []);
        foreach ((array) ($summary['tickets'] ?? []) as $t) {
            $f  = (string) ($t['finding'] ?? '');
            $id = (int) ($t['tickets_id'] ?? 0);
            if (isset($ids[$f]) && $id > 0) {
                $ids[$f][] = $id;
            }
        }

        $total = 0;
        foreach (self::FINDINGS as $f) {
            $total += max(0, (int) ($open[$f] ?? 0));
        }
        if ($total === 0) {
            return 'no open Sophos tickets';
        }

        for ($cap = self::MAX_IDS_PER_FINDING; $cap >= 0; $cap--) {
            $parts = [];
            foreach (self::FINDINGS as $f) {
                $n = max(0, (int) ($open[$f] ?? 0));
                if ($n === 0) {
                    continue;
                }
                $shown = array_slice($ids[$f], 0, $cap);
                $part  = $f . ' ' . $n;
                if ($shown !== []) {
                    $part .= ': ' . implode(' ', array_map(static fn (int $i): string => '#' . $i, $shown));
                    if ($n > count($shown)) {
                        $part .= ' +' . ($n - count($shown)) . ' more';
                    }
                }
                $parts[] = $part;
            }
            $text = sprintf('open Sophos tickets %d (%s)', $total, implode('; ', $parts));
            if (strlen($text) <= self::MAX_COMMENT_BYTES) {
                return $text;
            }
        }

        // Counts alone did not fit (cannot happen with five findings); hard stop.
        return substr($text, 0, self::MAX_COMMENT_BYTES);
    }

    /**
     * Reader (staging-tested): sophosinfo's ticket summary over all entities.
     *
     * @return array<string,mixed>
     */
    public static function read(): array
    {
        return (array) \GlpiPlugin\Sophosinfo\Api::ticketSummary(SophosKri::allEntityIds());
    }
}
